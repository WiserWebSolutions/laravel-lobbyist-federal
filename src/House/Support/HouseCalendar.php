<?php

namespace WiserWebSolutions\Lobbyist\House\Support;

use Carbon\CarbonImmutable;
use WiserWebSolutions\Lobbyist\Data\ChamberSessionDay;
use WiserWebSolutions\Lobbyist\Data\ChamberSessionDayCollection;
use WiserWebSolutions\Lobbyist\Data\FloorCalendarEntry;
use WiserWebSolutions\Lobbyist\Data\FloorCalendarEntryCollection;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;

final class HouseCalendar
{
    private const FLOOR = 'https://docs.house.gov/floor/';

    public function __construct(private readonly HouseClient $client) {}

    public function sessionDays(): ChamberSessionDayCollection
    {
        $feed = $this->client->publicDocument('https://votingdays.house.gov/voting-days.ics');
        $feed = preg_replace('/\r?\n[ \t]/', '', trim($feed));
        if (! str_starts_with($feed, 'BEGIN:VCALENDAR') || ! str_ends_with($feed, 'END:VCALENDAR')
            || substr_count($feed, 'BEGIN:VEVENT') !== substr_count($feed, 'END:VEVENT')) {
            throw new SourceUnavailable('Incomplete House voting calendar.');
        }

        $days = [];
        $recognized = false;
        preg_match_all('/BEGIN:VEVENT\R(.*?)\REND:VEVENT/s', $feed, $events);
        foreach ($events[1] as $event) {
            $fields = [];
            foreach (preg_split('/\R/', $event) as $line) {
                [$key, $value] = array_pad(explode(':', $line, 2), 2, '');
                $fields[explode(';', $key)[0]] = trim($value);
            }
            $category = $fields['CATEGORIES'] ?? '';
            if (! in_array($category, ['Vote Day', 'Added Vote Day', 'Pro Forma Session', 'Canceled Vote Day'], true)) {
                continue;
            }
            $recognized = true;
            if ($category === 'Canceled Vote Day' || ($fields['STATUS'] ?? '') === 'CANCELLED') {
                continue;
            }
            $start = $fields['DTSTART'] ?? '';
            if (! preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $start, $date)
                || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
                throw new SourceUnavailable('Invalid House session date.');
            }

            $day = "{$date[1]}-{$date[2]}-{$date[3]}";
            $days[$day] = new ChamberSessionDay([
                'identifier' => SourceIdentifier::qualify('congress', 'session-day', 'house', $day),
                'chamber' => Chamber::House, 'date' => $day,
                'voting_day' => $category !== 'Pro Forma Session',
                'tentative' => ($fields['STATUS'] ?? '') === 'TENTATIVE',
                'url' => 'https://www.house.gov/voting-days',
            ]);
        }
        if (! $recognized) {
            throw new SourceUnavailable('Unrecognized House voting calendar.');
        }
        ksort($days);

        return new ChamberSessionDayCollection(array_values($days));
    }

    public function floorEntries(): FloorCalendarEntryCollection
    {
        $index = $this->client->publicDocument(self::FLOOR);
        if (! preg_match('~/billsthisweek/(\d{8})/\1\.xml~i', $index, $matches)) {
            throw new SourceUnavailable('House weekly floor calendar link missing.');
        }
        $week = $matches[1];
        $url = "https://docs.house.gov/billsthisweek/{$week}/{$week}.xml";
        $xml = simplexml_load_string($this->client->publicDocument($url), options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || $xml->getName() !== 'floorschedule'
            || str_replace('-', '', (string) $xml['week-date']) !== $week
            || ! checkdate((int) substr($week, 4, 2), (int) substr($week, 6, 2), (int) substr($week, 0, 4))
            || ! ctype_digit((string) $xml['congress-num']) || (int) $xml['congress-num'] < 1
            || ! isset($xml->category->{'floor-items'})) {
            throw new SourceUnavailable('Invalid House floor schedule.');
        }

        $congress = (int) $xml['congress-num'];
        $today = CarbonImmutable::today('America/New_York');
        if ($week < $today->subDays(6)->format('Ymd') || $congress < FederalIdentity::currentCongress()) {
            return new FloorCalendarEntryCollection;
        }

        $entries = [];
        foreach ($xml->category as $category) {
            foreach ($category->{'floor-items'}->{'floor-item'} as $item) {
                $label = trim((string) $item->{'legis-num'});
                if ((string) $item['remove-date'] !== '' || $label === '' || str_contains($label, '_')) {
                    continue;
                }
                // Amendment descriptions precede the underlying measure number.
                if (! preg_match('/\b([HS]\.?\s*(?:(?:J|Con)\.?\s*)?(?:Res\.?|R\.?)?)\s*(\d+)$/i', $label, $parts)) {
                    throw new SourceUnavailable('Unrecognized House floor measure: '.$label);
                }
                $type = strtoupper(preg_replace('/[\s.]/', '', $parts[1]));
                if (! in_array(strtolower($type), FederalIdentity::TYPES, true) || (int) $parts[2] < 1) {
                    throw new SourceUnavailable('Invalid House floor measure: '.$label);
                }
                $id = FederalIdentity::billId($congress, $type, $parts[2]);
                $entries[$id] = new FloorCalendarEntry(
                    chamber: Chamber::House,
                    designator: $type.$parts[2],
                    calendar: 'weekly',
                    billId: $id,
                    category: 'Week of '.(string) $xml['week-date'],
                    title: trim((string) $item->{'floor-text'}),
                    url: self::FLOOR,
                );
            }
        }

        return new FloorCalendarEntryCollection(array_values($entries));
    }
}
