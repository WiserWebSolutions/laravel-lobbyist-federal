<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Events\SourceRequestStarting;
use WiserWebSolutions\Lobbyist\Exceptions\SourceRateLimited;
use WiserWebSolutions\Lobbyist\Govinfo\Exceptions\GovinfoMetadataPending;
use WiserWebSolutions\Lobbyist\Support\RequestIdentity;

class GovinfoClient
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config) {}

    public function hasKey(): bool
    {
        return filled($this->config['api_key'] ?? null);
    }

    /** @return array<string, mixed> */
    public function search(string $query, string $offsetMark = '*'): array
    {
        if (! $this->hasKey()) {
            throw new RuntimeException('Set GOVINFO_API_KEY, CONGRESS_API_KEY, or DATA_GOV_API_KEY to retrieve official Congressional Record vote metadata.');
        }

        return json_decode($this->request('https://api.govinfo.gov/search', [
            'query' => $query, 'pageSize' => 100, 'offsetMark' => $offsetMark,
            'sorts' => [['field' => 'lastModified', 'sortOrder' => 'DESC']],
        ], 'POST'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function publicDocument(string $url, bool $cached = false): string
    {
        if (! str_starts_with($url, 'https://www.govinfo.gov/')) {
            throw new RuntimeException('Unsupported GovInfo document host.');
        }

        return $cached
            ? Cache::remember('lobbyist-govinfo:document:'.hash('sha256', $url), (int) ($this->config['cache_ttl'] ?? 1800), fn (): string => $this->request($url))
            : $this->request($url);
    }

    public function download(string $url, string $path): void
    {
        if (! str_starts_with($url, 'https://www.govinfo.gov/bulkdata/BILLSTATUS/')) {
            throw new RuntimeException('Unsupported GovInfo archive URL.');
        }
        $this->reserve($url);
        $response = Http::withHeaders(RequestIdentity::headers('Laravel-Lobbyist-Federal', $this->config))
            ->timeout(600)->withOptions(['sink' => $path, 'allow_redirects' => false])->get($url);
        if ($response->status() === 429) {
            throw new SourceRateLimited(max(60, (int) $response->header('Retry-After')));
        }
        $response->throw();
        if (! $response->successful()) {
            throw new RuntimeException('The official GovInfo archive returned an unexpected redirect.');
        }
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $url, array $parameters = [], string $method = 'GET'): string
    {
        $metadataRetryKey = 'lobbyist-govinfo:metadata-retry:'.hash('sha256', $url);
        $isMetadata = str_starts_with($url, 'https://www.govinfo.gov/metadata/');
        if ($isMetadata) {
            $retryAfter = (int) Cache::get($metadataRetryKey, 0) - now()->getTimestamp();
            if ($retryAfter > 0) {
                throw new GovinfoMetadataPending($retryAfter);
            }
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->reserve($url);
            try {
                $request = Http::withHeaders(RequestIdentity::headers('Laravel-Lobbyist-Federal', $this->config))
                    ->timeout((int) ($this->config['timeout'] ?? 45))->withOptions(['allow_redirects' => false]);
                if (str_starts_with($url, 'https://api.govinfo.gov/')) {
                    $request = $request->withHeaders(['X-Api-Key' => (string) ($this->config['api_key'] ?? '')]);
                }
                $response = $method === 'POST' ? $request->post($url, $parameters) : $request->get($url, $parameters);
            } catch (ConnectionException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }

                continue;
            }
            if ($response->status() === 429) {
                throw new SourceRateLimited(max(60, (int) $response->header('Retry-After')));
            }
            if ($response->status() === 503 && filled($response->header('Retry-After'))) {
                $retryAfter = max(30, (int) $response->header('Retry-After'));
                if ($isMetadata) {
                    Cache::put($metadataRetryKey, now()->getTimestamp() + $retryAfter, $retryAfter);

                    throw new GovinfoMetadataPending($retryAfter);
                }

                throw new SourceRateLimited($retryAfter);
            }
            if ($response->serverError() && $attempt < 2) {
                continue;
            }
            $response->throw();
            if (! $response->successful()) {
                throw new RuntimeException('The official GovInfo source returned an unexpected redirect.');
            }

            return $response->body();
        }
        throw new RuntimeException('GovInfo request failed.');
    }

    private function reserve(string $url): void
    {
        if (str_starts_with($url, 'https://api.govinfo.gov/')) {
            $key = 'lobbyist-govinfo:rate:'.hash('sha256', (string) ($this->config['api_key'] ?? ''));
            if (RateLimiter::tooManyAttempts($key, (int) ($this->config['requests_per_hour'] ?? 4000))) {
                throw new SourceRateLimited(RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, 3600);
        }
        event(new SourceRequestStarting('govinfo.gov', (string) parse_url($url, PHP_URL_PATH)));
    }
}
