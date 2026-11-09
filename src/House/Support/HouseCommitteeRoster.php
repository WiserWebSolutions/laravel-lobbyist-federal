<?php

namespace WiserWebSolutions\Lobbyist\House\Support;

use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Committee;
use WiserWebSolutions\Lobbyist\Data\CommitteeAssignment;
use WiserWebSolutions\Lobbyist\Data\CommitteeAssignmentCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeCollection;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;
use WiserWebSolutions\Lobbyist\Support\Xml;

final class HouseCommitteeRoster
{
    public function __construct(private readonly HouseClient $client) {}

    public function supplementCommittees(CommitteeCollection $committees): CommitteeCollection
    {
        $data = Xml::xmlArray($this->client->publicDocument('https://clerk.house.gov/xml/lists/MemberData.xml', cached: true));
        if ((int) ($data['title-info']['congress-num'] ?? 0) !== FederalIdentity::currentCongress()) {
            throw new RuntimeException('The official House committee directory is not for the current Congress.');
        }
        $byId = $this->index($committees);
        foreach (Xml::items($data['committees'] ?? [], 'committee') as $record) {
            if (($record['@attributes']['type'] ?? '') === 'joint') {
                continue;
            }
            $code = $record['@attributes']['comcode'] ?? '';
            if (! preg_match('/^[A-Z]{2}[0-9]{2}$/', $code)) {
                continue;
            }
            $id = SourceIdentifier::qualify('congress', 'committee', 'hs'.strtolower($code));
            $byId[$id] ??= new Committee(['id' => $id, 'name' => $record['committee-fullname'], 'chamber' => Chamber::House,
                'state' => StateEnum::US, 'source' => 'clerk.house.gov', 'url' => 'https://clerk.house.gov/xml/lists/MemberData.xml']);
            foreach (Xml::items($record, 'subcommittee') as $child) {
                $childCode = $child['@attributes']['subcomcode'] ?? '';
                if (! preg_match('/^[A-Z]{2}[0-9]{2}$/', $childCode)) {
                    continue;
                }
                $childId = SourceIdentifier::qualify('congress', 'committee', 'hs'.strtolower($childCode));
                $byId[$childId] ??= new Committee(['id' => $childId, 'name' => $child['subcommittee-fullname'], 'chamber' => Chamber::House,
                    'state' => StateEnum::US, 'parent_id' => $id, 'source' => 'clerk.house.gov', 'url' => 'https://clerk.house.gov/xml/lists/MemberData.xml']);
            }
        }

        return new CommitteeCollection(array_values($byId));
    }

    /** @return list<CommitteeAssignment> */
    private function house(string $xml, CommitteeCollection $committees): array
    {
        $data = Xml::xmlArray($xml);
        if ((int) ($data['title-info']['congress-num'] ?? 0) !== FederalIdentity::currentCongress()) {
            throw new RuntimeException('The official House committee roster is not for the current Congress.');
        }
        $byId = $this->index($committees);
        $jointIds = [];
        foreach (Xml::items($data['committees'] ?? [], 'committee') as $record) {
            if (($record['@attributes']['type'] ?? '') !== 'joint') {
                continue;
            }
            $matching = $committees->filter(fn (Committee $committee): bool => $committee->chamber === Chamber::Joint
                && $this->nameKey($committee->name) === $this->nameKey($record['committee-fullname'] ?? ''));
            if ($matching->count() === 1) {
                $jointIds[strtolower($record['@attributes']['comcode'])] = $matching->first();
            }
        }
        $assignments = [];
        foreach (Xml::items($data['members'] ?? [], 'member') as $member) {
            $bioguide = $member['member-info']['bioguideID'] ?? null;
            if (! is_string($bioguide) || ! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide)) {
                continue;
            }
            foreach (['committee' => 'comcode', 'subcommittee' => 'subcomcode'] as $kind => $attribute) {
                foreach (Xml::items($member['committee-assignments'] ?? [], $kind) as $assignment) {
                    $code = strtolower((string) ($assignment['@attributes'][$attribute] ?? ''));
                    $committee = ($byId[SourceIdentifier::qualify('congress', 'committee', 'hs'.$code)] ?? null);
                    if ($committee === null) {
                        $committee = $jointIds[$code] ?? null;
                    }
                    if ($committee !== null) {
                        $assignments[] = $this->assignment($committee, $bioguide, $member['member-info']['official-name'] ?? '',
                            $assignment['@attributes']['leadership'] ?? null, $committees, 'clerk.house.gov');
                    }
                }
            }
        }
        if ($assignments === []) {
            throw new RuntimeException('The official House roster contained no recognized committee assignments.');
        }

        return $assignments;
    }

    public function assignments(CommitteeCollection $committees): CommitteeAssignmentCollection
    {
        return new CommitteeAssignmentCollection($this->house($this->client->publicDocument('https://clerk.house.gov/xml/lists/MemberData.xml', cached: true), $committees));
    }

    private function assignment(Committee $committee, string $bioguide, string $name, ?string $position, CommitteeCollection $committees, string $source): CommitteeAssignment
    {
        return new CommitteeAssignment(['committee_id' => $committee->id, 'committee' => $committee->name, 'chamber' => $committee->chamber,
            'legislator_id' => FederalIdentity::memberId($bioguide), 'legislator_name' => $name, 'position' => $position,
            'parent_committee_id' => $committee->parentId, 'parent_committee' => $committees->firstWhere('id', $committee->parentId)?->name, 'source' => $source]);
    }

    private function nameKey(string $name): string
    {
        $name = preg_replace('/\b(subcommittee|committee|on|the|and)\b/i', '', $name) ?? '';

        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $name) ?? '');
    }

    /** @return array<string, Committee> */
    private function index(CommitteeCollection $committees): array
    {
        $index = [];
        foreach ($committees as $committee) {
            $index[(string) $committee->id] = $committee;
        }

        return $index;
    }
}
