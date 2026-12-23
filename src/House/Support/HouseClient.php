<?php

namespace WiserWebSolutions\Lobbyist\House\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Events\SourceRequestStarting;
use WiserWebSolutions\Lobbyist\Exceptions\SourceRateLimited;
use WiserWebSolutions\Lobbyist\Support\RequestIdentity;

class HouseClient
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config = []) {}

    public function publicDocument(string $url, bool $cached = false): string
    {
        if (! str_starts_with($url, 'https://clerk.house.gov/')
            && $url !== 'https://votingdays.house.gov/voting-days.ics'
            && $url !== 'https://docs.house.gov/floor/'
            && ! preg_match('~^https://docs\.house\.gov/billsthisweek/(\d{8})/\1\.xml$~D', $url)) {
            throw new RuntimeException('Unsupported House document host.');
        }
        try {
            return $cached
                ? Cache::remember('lobbyist-house:document:'.hash('sha256', $url), (int) ($this->config['cache_ttl'] ?? 1800), fn (): string => $this->request($url))
                : $this->request($url);
        } catch (RequestException $exception) {

            throw $exception;
        }
    }

    private function request(string $url): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            event(new SourceRequestStarting('clerk.house.gov', (string) parse_url($url, PHP_URL_PATH)));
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
            $response->throw();
            if (! $response->successful()) {
                throw new RuntimeException('The official House source returned an unexpected redirect.');
            }

            return $response->body();
        }
        throw new RuntimeException('Official House request failed.');
    }
}
