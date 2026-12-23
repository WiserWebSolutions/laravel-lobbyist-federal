<?php

namespace WiserWebSolutions\Lobbyist\Senate\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Events\SourceRequestStarting;
use WiserWebSolutions\Lobbyist\Exceptions\SourceRateLimited;
use WiserWebSolutions\Lobbyist\Senate\Exceptions\SenateAccessDenied;
use WiserWebSolutions\Lobbyist\Support\RequestIdentity;

class SenateClient
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config = []) {}

    public function publicDocument(string $url, bool $cached = false): string
    {
        if (! str_starts_with($url, 'https://www.senate.gov/')) {
            throw new RuntimeException('Unsupported Senate document host.');
        }
        try {
            return $cached
                ? Cache::remember('lobbyist-senate:document:'.hash('sha256', $url), (int) ($this->config['cache_ttl'] ?? 1800), fn (): string => $this->request($url))
                : $this->request($url);
        } catch (RequestException $exception) {
            if (str_starts_with($url, 'https://www.senate.gov/legislative/LIS/roll_call_votes/')
                && $exception->response->status() === 403 && str_contains($exception->response->body(), 'Senate.gov - Unauthorized')) {
                preg_match('/Reference ID:\s*([0-9][A-Za-z0-9.:-]*)/', strip_tags($exception->response->body()), $matches);
                throw new SenateAccessDenied($url, $matches[1] ?? null);
            }
            throw $exception;
        }
    }

    /** An unpublished annual calendar redirects to the Senate's missing-file page. */
    public function openingSchedule(int $year): ?string
    {
        $body = $this->request("https://www.senate.gov/legislative/{$year}_schedule.xml", optional: true);

        return $body === '' ? null : $body;
    }

    private function request(string $url, bool $optional = false): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            event(new SourceRequestStarting('senate.gov', (string) parse_url($url, PHP_URL_PATH)));
            try {
                $response = Http::withHeaders(RequestIdentity::headers('Laravel-Lobbyist-Federal', $this->config))
                    ->timeout((int) ($this->config['timeout'] ?? 45))->withOptions(['allow_redirects' => false])->get($url);
            } catch (ConnectionException $exception) {
                if ($attempt === 2) {
                    throw $exception;
                }

                continue;
            }
            if ($response->status() === 429) {
                throw new SourceRateLimited(max(60, (int) $response->header('Retry-After')));
            }
            if ($response->serverError() && $attempt < 2) {
                continue;
            }
            if ($optional && ($response->notFound() || ($response->redirect()
                && str_ends_with($response->header('Location'), '/file_not_found.htm')))) {
                return '';
            }
            $response->throw();
            if (! $response->successful()) {
                throw new RuntimeException('The official Senate source returned an unexpected redirect.');
            }

            return $response->body();
        }
        throw new RuntimeException('Official Senate request failed.');
    }
}
