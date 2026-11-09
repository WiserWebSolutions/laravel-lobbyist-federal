<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Govinfo\Exceptions\GovinfoMetadataPending;
use WiserWebSolutions\Lobbyist\Govinfo\Exceptions\GovinfoVoteNotAvailable;

final class GovinfoVoteSource
{
    public function __construct(private readonly GovinfoClient $client) {}

    public function vote(int $congress, int $session, int $roll, string $identifier, string $officialUrl, ?string $billId = null, ?CarbonInterface $votedOn = null): Vote
    {
        $query = 'collection:CREC chamber:senate congress:'.$congress.' session:'.$session.' votenumber:'.$roll;
        $records = Cache::remember('lobbyist-govinfo:vote-search:v1:'.hash('sha256', $query), 1800, fn (): array => $this->records($query));
        $found = null;
        $signature = null;
        foreach ($records as $record) {
            $package = $record['packageId'] ?? '';
            $granule = $record['granuleId'] ?? '';
            if (! preg_match('/^(CREC-[0-9]{4}-[0-9]{2}-[0-9]{2})(?:-i[0-9]+)?$/', $package, $packageParts)
                || ! preg_match('/^'.preg_quote($packageParts[1], '/').'-[A-Za-z0-9-]+$/', $granule)) {
                throw new RuntimeException('GovInfo returned an invalid Congressional Record identifier.');
            }
            $url = 'https://www.govinfo.gov/app/details/'.$package.'/'.$granule;
            $packageGranule = null;
            try {
                $xml = $this->client->publicDocument('https://www.govinfo.gov/metadata/granule/'.$package.'/'.$granule.'/mods.xml', cached: true);
            } catch (GovinfoMetadataPending $exception) {
                try {
                    $xml = $this->client->publicDocument('https://www.govinfo.gov/metadata/pkg/'.$package.'/mods.xml', cached: true);
                    $packageGranule = $granule;
                } catch (GovinfoMetadataPending $packageException) {
                    throw new GovinfoVoteNotAvailable($identifier, $packageException->getMessage());
                }
            }
            $vote = GovinfoVoteMapper::fromMods($xml, $congress, $session, $roll, $identifier, $url, $officialUrl, $billId, $votedOn, $packageGranule);
            if ($vote === null) {
                continue;
            }
            $positions = [];
            foreach ($vote->positions() as $position) {
                $positions[(string) $position->legislatorId] = $position->position?->value;
            }
            ksort($positions);
            $candidateSignature = hash('sha256', json_encode($positions, JSON_THROW_ON_ERROR));
            if ($signature !== null && $signature !== $candidateSignature) {
                throw new GovinfoVoteNotAvailable($identifier, 'official publications contain conflicting member positions.');
            }
            $found ??= $vote;
            $signature = $candidateSignature;
        }

        return $found ?? throw new GovinfoVoteNotAvailable($identifier, 'no complete matching Congressional Record vote has been published.');
    }

    /** @return list<array<string, mixed>> */
    private function records(string $query): array
    {
        $offset = '*';
        $seen = [];
        $records = [];
        do {
            $seen[$offset] = true;
            $response = $this->client->search($query, $offset);
            if (! isset($response['results']) || ! is_array($response['results'])) {
                throw new RuntimeException('GovInfo returned an incomplete vote search response.');
            }
            foreach ($response['results'] as $record) {
                $records[] = array_intersect_key($record, array_flip(['packageId', 'granuleId', 'title', 'dateIssued', 'lastModified']));
            }
            if (count($records) >= (int) ($response['count'] ?? count($records))) {
                break;
            }
            $offset = (string) ($response['offsetMark'] ?? '');
            if ($offset === '' || isset($seen[$offset])) {
                throw new RuntimeException('GovInfo vote search pagination did not advance.');
            }
        } while (true);

        return $records;
    }
}
