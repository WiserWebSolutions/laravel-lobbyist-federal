<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Support;

use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Bill;
use WiserWebSolutions\Lobbyist\Data\BillDocument;
use WiserWebSolutions\Lobbyist\Data\BillHistoryEntry;
use WiserWebSolutions\Lobbyist\Data\BillText;
use WiserWebSolutions\Lobbyist\Data\CommitteeReferral;
use WiserWebSolutions\Lobbyist\Data\Legislator;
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

final class GovinfoMapper
{
    public const TYPES = ['hr', 's', 'hres', 'sres', 'hjres', 'sjres', 'hconres', 'sconres'];

    public static function currentCongress(): int
    {
        return FederalIdentity::currentCongress();
    }

    public static function session(int $congress): Session
    {
        return new Session([...FederalIdentity::session($congress)->meta, 'source' => 'govinfo']);
    }

    public static function billId(int $congress, string $type, int|string $number): string
    {
        return FederalIdentity::billId($congress, $type, $number);
    }

    public static function memberId(string $bioguide): string
    {
        return FederalIdentity::memberId($bioguide);
    }

    /** @return array<string, mixed> */
    public static function xmlArray(string $xml): array
    {
        return Xml::xmlArray($xml);
    }

    public static function billFromXml(string $xml): Bill
    {
        $payload = self::xmlArray($xml);
        if (! isset($payload['bill'])) {
            throw new RuntimeException('Bill Status XML has no bill record.');
        }

        return self::bill($payload['bill']);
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
                'source' => 'govinfo', 'reference_kind' => 'section']);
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
                    'description' => $action['text'] ?? '', 'url' => $vote['url'] ?? '', 'source' => 'govinfo']);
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
                'bill_id' => $id, 'source' => 'govinfo', 'type' => BillDocumentType::OfficialSummary,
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
            'source' => 'govinfo', 'shallow' => $shallow, 'raw' => [...$payload, '_source' => 'govinfo', 'data_source' => 'www.govinfo.gov/bulkdata/BILLSTATUS',
                'official_summary' => trim(strip_tags(html_entity_decode($description))), 'measure_type' => $measure->value],
        ]);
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
