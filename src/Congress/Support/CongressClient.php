<?php

namespace WiserWebSolutions\Lobbyist\Congress\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\LazyCollection;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Congress\Exceptions\FederalRateLimited;
use WiserWebSolutions\Lobbyist\Events\SourceRequestStarting;
use WiserWebSolutions\Lobbyist\Support\RequestIdentity;

class CongressClient
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config) {}

    public function hasKey(): bool
    {
        return filled($this->config['api_key'] ?? null);
    }

    /** @return array<string, mixed> */

    /** @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    public function get(string $path, array $parameters = []): array
    {
        if (! $this->hasKey()) {
            throw new RuntimeException('Set CONGRESS_API_KEY to enable Congress.gov API synchronization. Select a configured bulk dataset provider separately.');
        }
        $baseUrl = rtrim($this->config['api_url'] ?? 'https://api.congress.gov/v3', '/');
        if ($baseUrl !== 'https://api.congress.gov/v3') {
            throw new RuntimeException('The Congress driver requires the official api.congress.gov endpoint.');
        }
        $url = $baseUrl.'/'.ltrim($path, '/');

        return json_decode($this->request($url, ['format' => 'json', ...$parameters]), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $parameters
     * @return LazyCollection<int, array<string, mixed>>
     */
    public function pages(string $path, string $key, array $parameters = []): LazyCollection
    {
        return LazyCollection::make(function () use ($path, $key, $parameters): iterable {
            $offset = 0;
            do {
                $page = $this->get($path, [...$parameters, 'limit' => 250, 'offset' => $offset]);
                if (! isset($page[$key]) || ! is_array($page[$key])) {
                    throw new RuntimeException('Congress.gov returned an incomplete '.$key.' response.');
                }
                foreach ($page[$key] as $record) {
                    yield $record;
                }
                $next = $page['pagination']['next'] ?? null;
                if ($next === null) {
                    break;
                }
                parse_str((string) parse_url($next, PHP_URL_QUERY), $query);
                $nextOffset = (int) ($query['offset'] ?? $offset + 250);
                if ($nextOffset <= $offset) {
                    throw new RuntimeException('Congress.gov pagination did not advance.');
                }
                $offset = $nextOffset;
            } while (true);
        });
    }

    /** @param array<string, mixed> $parameters */
    private function request(string $url, array $parameters = [], string $method = 'GET'): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->reserve($url);
            try {
                $request = Http::withHeaders(RequestIdentity::headers('Laravel-Lobbyist-Federal', $this->config))
                    ->timeout((int) ($this->config['timeout'] ?? 45))->withOptions(['allow_redirects' => false]);
                if (str_starts_with($url, rtrim($this->config['api_url'] ?? 'https://api.congress.gov/v3', '/').'/')) {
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
                throw new FederalRateLimited(max(60, (int) $response->header('Retry-After')));
            }
            if ($response->serverError() && $attempt < 2) {
                continue;
            }

            $response->throw();
            if (! $response->successful()) {
                throw new RuntimeException('The official federal source returned an unexpected redirect.');
            }

            return $response->body();
        }
        throw new RuntimeException('Federal request failed.');
    }

    private function reserve(string $url): void
    {
        $key = 'lobbyist-congress:rate:'.hash('sha256', (string) ($this->config['api_key'] ?? ''));
        if (RateLimiter::tooManyAttempts($key, (int) ($this->config['requests_per_hour'] ?? 4000))) {
            throw new FederalRateLimited(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 3600);
        event(new SourceRequestStarting('congress.gov', (string) parse_url($url, PHP_URL_PATH)));
    }
}
