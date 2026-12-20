<?php

namespace WiserWebSolutions\Lobbyist\CongressPress;

use WiserWebSolutions\Lobbyist\Data\BillDocument;
use WiserWebSolutions\Lobbyist\Data\LegislativeMemo;
use WiserWebSolutions\Lobbyist\Enums\BillDocumentType;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;

final class DearColleagueLetter
{
    /** @param array<string, mixed> $record */
    public static function fromRelease(array $record, Chamber $chamber, string $session, string $provider): ?LegislativeMemo
    {
        $text = $record['text'] ?? null;
        $title = $record['title'] ?? null;
        $url = $record['url'] ?? null;
        if (! is_string($text) || ! is_string($title) || trim($title) === ''
            || ! is_string($url) || self::publishingChamber($url) !== $chamber) {
            return null;
        }

        if (! preg_match('/^\h*[“"]?Dear\h+Colleagues?\h*[:,—–-]/imu', $text, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $body = trim(substr($text, $match[0][1]));
        $body = trim(preg_split('/^\h*(?:###|Print|Next Article)\h*\r?$/imu', $body, 2)[0]);
        if (! preg_match('/\b(?:co[- ]?sponsor(?:ing)?|co[- ]?sponsorship)\b/i', $body)
            || ! preg_match('/\b(?:bill|legislation|resolution|act|amendment|H\.?\s*R\.?\s*\d+|S\.\s*\d+)\b/i', $body)
            || ! preg_match('/\b(?:join|invite|encourage|urge|please|ask|contact|deadline|become|sign on)\b/i', $body)) {
            return null;
        }

        $bioguide = $record['member']['bioguide_id'] ?? null;

        $id = substr(hash('sha256', rtrim($url, '/')), 0, 32);

        return new LegislativeMemo(
            id: $id,
            provider: $provider,
            state: StateEnum::US,
            session: $session,
            chamber: $chamber,
            document: new BillDocument([
                'id' => SourceIdentifier::qualify($provider, 'memo', $session, $chamber->value, $id),
                'source' => $provider,
                'type' => BillDocumentType::DearColleagueLetter,
                'title' => trim($title),
                'body' => $body,
                'mime' => 'text/plain',
                'url' => $url,
                'published_at' => $record['date'],
            ]),
            publisherId: is_string($bioguide) && preg_match('/^[A-Z]\d{6}$/iD', $bioguide)
                ? FederalIdentity::memberId($bioguide) : null,
        );
    }

    /** Legacy chamber labels can reflect an earlier office held by the publisher. */
    private static function publishingChamber(string $url): ?Chamber
    {
        if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PORT) !== null) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            str_ends_with($host, '.senate.gov') => Chamber::Senate,
            str_ends_with($host, '.house.gov'),
            in_array($host, ['speaker.gov', 'www.speaker.gov', 'majorityleader.gov', 'www.majorityleader.gov'], true) => Chamber::House,
            default => null,
        };
    }
}
