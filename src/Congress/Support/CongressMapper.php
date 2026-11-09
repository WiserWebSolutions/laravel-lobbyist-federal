<?php

namespace WiserWebSolutions\Lobbyist\Congress\Support;

use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Bill;
use WiserWebSolutions\Lobbyist\Data\BillDocument;
use WiserWebSolutions\Lobbyist\Data\BillHistoryEntry;
use WiserWebSolutions\Lobbyist\Data\BillText;
use WiserWebSolutions\Lobbyist\Data\CommitteeReferral;
use WiserWebSolutions\Lobbyist\Data\Legislator;
use WiserWebSolutions\Lobbyist\Data\LegislatorTerm;
use WiserWebSolutions\Lobbyist\Data\Session;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Enums\BillDocumentType;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Enums\MeasureType;
use WiserWebSolutions\Lobbyist\Enums\SponsorType;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;
use WiserWebSolutions\Lobbyist\Support\Xml;

final class CongressMapper
{
    public const TYPES = ['hr', 's', 'hres', 'sres', 'hjres', 'sjres', 'hconres', 'sconres'];

    public static function currentCongress(): int
    {
        return FederalIdentity::currentCongress();
    }

    public static function session(int $congress): Session
    {
        return new Session([...FederalIdentity::session($congress)->meta, 'source' => 'congress']);
    }

    public static function billId(int $congress, string $type, int|string $number): string
    {
        return FederalIdentity::billId($congress, $type, $number);
    }

    public static function memberId(string $bioguide): string
    {
        return FederalIdentity::memberId($bioguide);
    }

    /** @return list<array<string, mixed>> */
    public static function items(mixed $value, string $wrapper = 'item'): array
    {
        return Xml::items($value, $wrapper);
    }

    /** @param array<string, mixed> $payload */
    public static function bill(array $payload, bool $shallow = false): Bill
    {
        $congress = (int) ($payload['congress'] ?? 0);
        $type = strtolower((string) ($payload['type'] ?? ''));
        $number = (int) ($payload['number'] ?? 0);
        $id = self::billId($congress, $type, $number);
        $actions = self::items($payload['actions'] ?? []);
        usort($actions, fn (array $a, array $b): int => strcmp(($a['actionDate'] ?? '').($a['actionTime'] ?? ''), ($b['actionDate'] ?? '').($b['actionTime'] ?? '')));
        $latest = $payload['latestAction'] ?? end($actions) ?: [];
        $measure = match ($type) {
            'hr', 's' => MeasureType::Bill,
            'hres', 'sres' => MeasureType::SimpleResolution,
            'hconres', 'sconres' => MeasureType::ConcurrentResolution,
            default => preg_match('/^Proposing an amendment/i', (string) ($payload['title'] ?? '')) ? MeasureType::ConstitutionalAmendment : MeasureType::JointResolution,
        };
        $history = array_map(fn (array $action): BillHistoryEntry => new BillHistoryEntry([
            'action' => self::string($action['text'] ?? ''), 'date' => $action['actionDate'] ?? null,
            'chamber' => self::actionChamber($action), 'importance' => in_array($action['type'] ?? '', ['BecameLaw', 'Veto', 'PassedHouse', 'PassedSenate'], true),
            'action_code' => $action['actionCode'] ?? null, 'source_type' => $action['type'] ?? null,
        ]), $actions);
        $referrals = [];
        foreach (self::items($payload['committees'] ?? []) as $committee) {
            foreach (self::items($committee['activities'] ?? []) as $activity) {
                if (! str_contains(strtolower((string) ($activity['name'] ?? '')), 'referred')) {
                    continue;
                }
                $referrals[] = new CommitteeReferral([
                    'committee_id' => SourceIdentifier::qualify('congress', 'committee', $committee['systemCode']),
                    'name' => $committee['name'], 'chamber' => strtolower($committee['chamber'] ?? ''),
                    'date' => $activity['date'] ?? null,
                ]);
            }
        }
        $sponsors = [];
        foreach (['sponsors' => SponsorType::Primary, 'cosponsors' => SponsorType::CoSponsor] as $key => $sponsorType) {
            foreach (self::items($payload[$key] ?? []) as $index => $person) {
                if (empty($person['bioguideId']) || ! empty($person['sponsorshipWithdrawnDate'])) {
                    continue;
                }
                $sponsors[] = new Legislator([
                    'id' => self::memberId($person['bioguideId']), 'state' => StateEnum::US,
                    'name' => trim(($person['firstName'] ?? '').' '.($person['lastName'] ?? '')) ?: ($person['fullName'] ?? ''),
                    'first_name' => $person['firstName'] ?? '', 'last_name' => $person['lastName'] ?? '',
                    'chamber' => str_starts_with($type, 'h') ? Chamber::House : Chamber::Senate,
                    'party' => $person['party'] ?? null, 'district' => $person['district'] ?? null,
                    'represented_state' => $person['state'] ?? null, 'sponsor_type' => $sponsorType,
                    'sponsor_order' => $index + 1, 'sponsored_on' => $person['sponsorshipDate'] ?? null,
                ]);
            }
        }
        $texts = [];
        foreach (self::items($payload['textVersions'] ?? []) as $version) {
            $links = [];
            foreach (self::items($version['formats'] ?? []) as $format) {
                $url = self::string($format['url'] ?? '');
                if ($url === '') {
                    continue;
                }
                $mime = str_ends_with($url, '.xml') ? 'application/xml' : (str_ends_with($url, '.pdf') ? 'application/pdf' : 'text/html');
                $links[$mime] = $url;
            }
            if ($links === []) {
                continue;
            }
            $url = $links['application/xml'] ?? $links['text/html'] ?? $links['application/pdf'];
            if (preg_match('~/pkg/(BILLS-[^/]+)/~', $url, $match)) {
                $package = $match[1];
                $links += ['application/pdf' => 'https://www.govinfo.gov/content/pkg/'.$package.'/pdf/'.$package.'.pdf',
                    'text/html' => 'https://www.govinfo.gov/content/pkg/'.$package.'/html/'.$package.'.htm'];
            } else {
                $package = hash('sha256', $url);
            }
            $texts[] = new BillText(['id' => SourceIdentifier::qualify('congress', 'text', $package),
                'bill_id' => $id, 'type' => $version['type'] ?? 'Published text', 'date' => $version['date'] ?? null,
                'mime' => array_search($url, $links, true), 'url' => $url, 'links' => $links,
                'source' => 'congress', 'reference_kind' => 'section']);
        }
        $votes = [];
        foreach ($actions as $action) {
            foreach (self::items($action['recordedVotes'] ?? [], 'recordedVote') as $vote) {
                $chamber = strtolower((string) ($vote['chamber'] ?? ''));
                if (! in_array($chamber, ['house', 'senate'], true)) {
                    continue;
                }
                $votes[] = new Vote(['id' => SourceIdentifier::qualify('congress', 'vote', $congress, $vote['sessionNumber'], $chamber, $vote['rollNumber']),
                    'bill_id' => $id, 'chamber' => $chamber, 'date' => $vote['date'] ?? $action['actionDate'] ?? null,
                    'description' => $action['text'] ?? '', 'url' => $vote['url'] ?? '', 'source' => 'congress']);
            }
        }
        $summaries = self::items($payload['summaries'] ?? [], 'summary');
        $summary = end($summaries) ?: [];
        $description = self::string($summary['text'] ?? $summary['cdata']['text'] ?? $payload['title'] ?? '');
        $documents = [];
        foreach ($summaries as $entry) {
            $body = trim(strip_tags(self::string($entry['text'] ?? $entry['cdata']['text'] ?? '')));
            if ($body === '') {
                continue;
            }
            $documents[] = new BillDocument([
                'id' => SourceIdentifier::qualify('congress', 'summary', $congress, $type, $number, $entry['versionCode'] ?? hash('sha256', $body)),
                'bill_id' => $id, 'source' => 'congress', 'type' => BillDocumentType::OfficialSummary,
                'title' => 'CRS summary'.(isset($entry['actionDesc']) ? ': '.$entry['actionDesc'] : ''),
                'body' => $body, 'url' => 'https://www.congress.gov/bill/'.$congress.'/'.match ($type) {
                    'hr' => 'house-bill', 's' => 'senate-bill', 'hres' => 'house-resolution', 'sres' => 'senate-resolution',
                    'hjres' => 'house-joint-resolution', 'sjres' => 'senate-joint-resolution',
                    'hconres' => 'house-concurrent-resolution', 'sconres' => 'senate-concurrent-resolution',
                    default => throw new RuntimeException('Invalid federal measure type.'),
                }.'/'.$number.'/summaries', 'published_at' => $entry['updateDate'] ?? $entry['actionDate'] ?? null,
                'authors' => [['id' => null, 'name' => 'Congressional Research Service']],
            ]);
        }
        $status = self::status($payload, $measure);

        return new Bill(['id' => $id, 'session_id' => $congress, 'state' => StateEnum::US, 'number' => strtoupper($type).$number,
            'title' => $payload['title'] ?? '', 'description' => trim(strip_tags(html_entity_decode($description))),
            'chamber' => str_starts_with($type, 'h') ? Chamber::House : Chamber::Senate,
            'measure_type' => $measure, 'status' => $status,
            'status_date' => $latest['actionDate'] ?? $payload['introducedDate'] ?? null,
            'last_action' => self::string($latest['text'] ?? ''), 'last_action_date' => $latest['actionDate'] ?? null,
            'url' => 'https://www.congress.gov/bill/'.$congress.'/'.match ($type) {
                'hr' => 'house-bill', 's' => 'senate-bill', 'hres' => 'house-resolution', 'sres' => 'senate-resolution',
                'hjres' => 'house-joint-resolution', 'sjres' => 'senate-joint-resolution',
                'hconres' => 'house-concurrent-resolution', 'sconres' => 'senate-concurrent-resolution',
                default => throw new RuntimeException('Invalid federal measure type.'),
            }.'/'.$number,
            'change_hash' => $payload['updateDateIncludingText'] ?? $payload['updateDate'] ?? null,
            'history' => $history, 'referrals' => $referrals, 'sponsors' => $sponsors, 'texts' => $texts, 'votes' => $votes,
            'documents' => $documents,
            'source' => 'congress', 'shallow' => $shallow, 'raw' => [...$payload, '_source' => 'congress',
                'official_summary' => trim(strip_tags(html_entity_decode($description))), 'measure_type' => $measure->value],
        ]);
    }

    /** @param array<string, mixed> $person */
    public static function member(array $person, ?int $congress = null): Legislator
    {
        $terms = self::items($person['terms'] ?? []);
        $current = end($terms) ?: [];
        if ($congress !== null) {
            $eligible = array_filter($terms, fn (array $term): bool => (int) ($term['congress'] ?? 0) === $congress);
            $current = end($eligible) ?: $current;
        }
        $bioguide = (string) ($person['bioguideId'] ?? '');
        if (! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide) || $terms === []) {
            throw new RuntimeException('Congress.gov returned incomplete member details.');
        }
        $chamber = Chamber::fromString($current['chamber'] ?? null);
        $partyHistory = $person['partyHistory'] ?? [];
        $cutoffYear = $congress === null || $congress === self::currentCongress() ? (int) now()->format('Y') : 1790 + ($congress - 1) * 2;
        $partyHistory = array_filter($partyHistory, fn (array $party): bool => (int) ($party['startYear'] ?? 0) <= $cutoffYear);
        usort($partyHistory, fn (array $left, array $right): int => ($left['startYear'] ?? 0) <=> ($right['startYear'] ?? 0));
        $latestParty = end($partyHistory) ?: [];
        $party = $current['partyCode'] ?? $latestParty['partyAbbreviation'] ?? $person['party'] ?? '';

        return new Legislator(['id' => self::memberId($bioguide), 'state' => StateEnum::US,
            'name' => $person['directOrderName'] ?? trim(($person['firstName'] ?? '').' '.($person['lastName'] ?? '')),
            'first_name' => $person['firstName'] ?? '', 'last_name' => $person['lastName'] ?? '', 'party' => $party,
            'chamber' => $chamber, 'district' => $current['district'] ?? null,
            'role' => match ($current['memberType'] ?? '') {
                'Senator' => 'U.S. Senator', 'Delegate' => 'U.S. Delegate', 'Resident Commissioner' => 'U.S. Resident Commissioner', default => 'U.S. Representative',
            },
            'represented_state' => $current['stateCode'] ?? null, 'active' => filter_var($person['currentMember'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'website_url' => $person['officialWebsiteUrl'] ?? $person['officialUrl'] ?? null, 'url' => 'https://www.congress.gov/member/'.$bioguide,
            'image_url' => $person['depiction']['imageUrl'] ?? null,
            'capitol_phone' => $person['addressInformation']['phoneNumber'] ?? null,
            'capitol_address' => ['street1' => $person['addressInformation']['officeAddress'] ?? null, 'city_state_zip' => 'Washington, DC '.($person['addressInformation']['zipCode'] ?? '')],
            'identifiers' => ['bioguide' => $bioguide],
            'terms' => array_map(fn (array $term): LegislatorTerm => new LegislatorTerm(
                chamber: (Chamber::fromString($term['chamber'] ?? null) ?? throw new RuntimeException('Congress.gov returned an unknown member chamber.'))->value, representedState: $term['stateCode'] ?? null,
                district: isset($term['district']) ? (string) $term['district'] : null, party: $term['partyCode'] ?? null,
                startYear: isset($term['startYear']) ? (int) $term['startYear'] : null,
                endYear: isset($term['endYear']) ? (int) $term['endYear'] : null,
            ), $terms), 'source' => 'congress', 'raw' => [...$person, 'data_source' => 'api.congress.gov', 'bioguide_id' => $bioguide]]);
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5)) : '';
    }

    /** @param array<string, mixed> $action */
    private static function actionChamber(array $action): ?string
    {
        $name = strtolower((string) ($action['sourceSystem']['name'] ?? ''));

        return str_contains($name, 'senate') ? 'senate' : (str_contains($name, 'house') ? 'house' : null);
    }

    /** @param array<string, mixed> $payload */
    private static function status(array $payload, MeasureType $measure): string
    {
        $actions = self::items($payload['actions'] ?? []);
        $text = implode("\n", array_map(fn (array $item): string => self::string($item['text'] ?? ''), $actions));
        if (self::items($payload['laws'] ?? []) !== [] || preg_match('/Became (Public|Private) Law|Signed by President/i', $text)) {
            return 'enacted';
        }
        if (preg_match('/Passed .*over veto|veto.*overridden/i', $text)) {
            return 'overridden';
        }
        if (preg_match('/Vetoed by President/i', $text)) {
            return 'vetoed';
        }
        $latest = self::string($payload['latestAction']['text'] ?? '');
        $passed = [];
        foreach ($actions as $action) {
            $sourceType = $action['type'] ?? '';
            $actionText = self::string($action['text'] ?? '');
            foreach (['House', 'Senate'] as $chamber) {
                if ($sourceType === 'Passed'.$chamber || preg_match('/^(?:Passed '.$chamber.'|(?:Resolution|Concurrent resolution) agreed to in '.$chamber.')\b/i', $actionText)) {
                    $passed[strtolower($chamber)] = true;
                }
            }
        }
        if (! $measure->requiresExecutiveApproval()) {
            $origin = str_starts_with(strtolower((string) ($payload['type'] ?? '')), 'h') ? 'house' : 'senate';
            if (($measure === MeasureType::SimpleResolution && isset($passed[$origin]))
                || ($measure !== MeasureType::SimpleResolution && isset($passed['house'], $passed['senate']))) {
                return 'adopted';
            }
        }
        if ((int) ($payload['congress'] ?? 0) < self::currentCongress()) {
            return 'expired';
        }
        if (preg_match('/Presented to President|Enrolled/i', $text)) {
            return 'enrolled';
        }
        if (preg_match('/Passed (House|Senate)/i', $text)) {
            return 'engrossed';
        }

        return preg_match('/Referred to/i', $latest) ? 'referred' : 'introduced';
    }
}
