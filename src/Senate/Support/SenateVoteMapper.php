<?php

namespace WiserWebSolutions\Lobbyist\Senate\Support;

use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Data\VoteCast;
use WiserWebSolutions\Lobbyist\Enums\VotePosition;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\Xml;

final class SenateVoteMapper
{
    /** @param list<array<string, mixed>> $roster */
    public static function fromXml(string $xml, string $identifier, string $url, ?string $billId, array $roster): Vote
    {
        $data = Xml::xmlArray($xml);
        $positions = [];
        $unresolved = [];
        $crosswalk = [];
        $congress = (int) (explode(':', $identifier)[2] ?? 0);
        foreach ($roster as $person) {
            $bioguide = $person['bioguideId'] ?? null;
            if (! is_string($bioguide) || ! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide)) {
                continue;
            }
            foreach (Xml::items($person['terms'] ?? []) as $term) {
                if (($term['chamber'] ?? '') === 'Senate' && (int) ($term['congress'] ?? 0) === $congress) {
                    $key = mb_strtolower(trim(($person['lastName'] ?? '').'|'.($term['stateCode'] ?? '')));
                    $crosswalk[$key][$bioguide] = $bioguide;
                }
            }
        }
        foreach (Xml::items($data['members'] ?? [], 'member') as $member) {
            $key = mb_strtolower(trim(($member['last_name'] ?? '').'|'.($member['state'] ?? '')));
            $matches = array_values($crosswalk[$key] ?? []);
            $bioguide = count($matches) === 1 ? $matches[0] : null;
            if ($bioguide === null) {
                $unresolved[] = $member['lis_member_id'] ?? '';

                continue;
            }
            $positions[] = new VoteCast(['legislator_id' => FederalIdentity::memberId($bioguide),
                'position' => $member['vote_cast'] ?? null, 'name' => trim(($member['first_name'] ?? '').' '.($member['last_name'] ?? ''))]);
        }
        $result = $data['vote_result'] ?? '';
        $description = trim(($data['vote_question_text'] ?? '').' '.($data['vote_title'] ?? ''));
        $date = $data['vote_date'] ?? null;
        if ($positions === []) {
            throw new RuntimeException('The federal roll call contains no resolvable member positions.');
        }
        $counts = array_fill_keys(array_map(fn (VotePosition $position): string => $position->value, VotePosition::cases()), 0);
        foreach ($positions as $position) {
            if ($position->position !== null) {
                $counts[$position->position->value]++;
            }
        }
        $published = $data['count'] ?? [];
        $keys = ['yea' => 'yeas', 'nay' => 'nays', 'present' => 'present', 'not_voting' => 'absent'];
        foreach ($keys as $key => $field) {
            if (isset($published[$field]) && is_numeric($published[$field])) {
                $counts[$key] = (int) $published[$field];
            }
        }
        $expected = array_sum($counts);
        $complete = $unresolved === [] && count($positions) === $expected;

        return new Vote(['id' => $identifier, 'bill_id' => $billId, 'chamber' => 'senate',
            'date' => $date, 'description' => $description, 'yea' => $counts['yea'], 'nay' => $counts['nay'],
            'nv' => $counts['not_voting'], 'absent' => $counts['absent'], 'present' => $counts['present'],
            'passed' => match (strtolower(trim((string) $result))) {
                'passed', 'agreed to', 'amendment agreed to', 'bill passed', 'resolution agreed to', 'cloture motion agreed to' => true,
                'failed', 'rejected', 'amendment rejected', 'bill failed', 'cloture motion rejected' => false,
                default => null,
            },
            'url' => $url, 'positions' => $positions, 'source' => 'senate.gov', 'unresolved_member_ids' => $unresolved,
            'source_hash' => hash('sha256', $xml), 'raw' => ['source' => 'senate.gov', 'source_hash' => hash('sha256', $xml),
                'total' => $expected, 'result' => $result, 'unresolved_member_ids' => $unresolved, 'positions_complete' => $complete]]);
    }
}
