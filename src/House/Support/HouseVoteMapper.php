<?php

namespace WiserWebSolutions\Lobbyist\House\Support;

use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Data\VoteCast;
use WiserWebSolutions\Lobbyist\Enums\VotePosition;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\Xml;

final class HouseVoteMapper
{
    /** @param list<array<string, mixed>> $roster */
    public static function fromXml(string $xml, string $identifier, string $url, ?string $billId, array $roster): Vote
    {
        $data = Xml::xmlArray($xml);
        $positions = [];
        $unresolved = [];
        foreach (Xml::items($data['vote-data'] ?? [], 'recorded-vote') as $cast) {
            $bioguide = $cast['legislator']['@attributes']['name-id'] ?? null;
            if (! is_string($bioguide) || ! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide)) {
                $unresolved[] = (string) ($bioguide ?? '');

                continue;
            }
            $positions[] = new VoteCast(['legislator_id' => FederalIdentity::memberId($bioguide),
                'position' => $cast['vote'] ?? null]);
        }
        $metadata = $data['vote-metadata'] ?? throw new RuntimeException('House vote metadata is missing.');
        $result = $metadata['vote-result'] ?? '';
        $description = trim(($metadata['vote-question'] ?? '').' '.($metadata['vote-desc'] ?? ''));
        $date = $metadata['action-date'] ?? null;
        if ($positions === []) {
            throw new RuntimeException('The federal roll call contains no resolvable member positions.');
        }
        $counts = array_fill_keys(array_map(fn (VotePosition $position): string => $position->value, VotePosition::cases()), 0);
        foreach ($positions as $position) {
            if ($position->position !== null) {
                $counts[$position->position->value]++;
            }
        }
        $published = $data['vote-metadata']['vote-totals']['totals-by-vote'] ?? [];
        $keys = ['yea' => 'yea-total', 'nay' => 'nay-total', 'present' => 'present-total', 'not_voting' => 'not-voting-total'];
        foreach ($keys as $key => $field) {
            if (isset($published[$field]) && is_numeric($published[$field])) {
                $counts[$key] = (int) $published[$field];
            }
        }
        $expected = array_sum($counts);
        $complete = $unresolved === [] && count($positions) === $expected;

        return new Vote(['id' => $identifier, 'bill_id' => $billId, 'chamber' => 'house',
            'date' => $date, 'description' => $description, 'yea' => $counts['yea'], 'nay' => $counts['nay'],
            'nv' => $counts['not_voting'], 'absent' => $counts['absent'], 'present' => $counts['present'],
            'passed' => match (strtolower(trim((string) $result))) {
                'passed', 'agreed to', 'amendment agreed to', 'bill passed', 'resolution agreed to', 'cloture motion agreed to' => true,
                'failed', 'rejected', 'amendment rejected', 'bill failed', 'cloture motion rejected' => false,
                default => null,
            },
            'url' => $url, 'positions' => $positions, 'source' => 'clerk.house.gov', 'unresolved_member_ids' => $unresolved,
            'source_hash' => hash('sha256', $xml), 'raw' => ['source' => 'clerk.house.gov', 'source_hash' => hash('sha256', $xml),
                'total' => $expected, 'result' => $result, 'unresolved_member_ids' => $unresolved, 'positions_complete' => $complete]]);
    }
}
