<?php

namespace WiserWebSolutions\Lobbyist\Senate\Support;

use Carbon\CarbonImmutable;
use WiserWebSolutions\Lobbyist\Data\ChamberSessionDay;
use WiserWebSolutions\Lobbyist\Data\ChamberSessionDayCollection;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;

final class SenateCalendar
{
    public function __construct(private readonly SenateClient $client) {}

    public function sessionDays(): ChamberSessionDayCollection
    {
        $feed = $this->client->publicDocument('https://www.senate.gov/legislative/schedule/floor_schedule.xml');
        $xml = simplexml_load_string($feed, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $sessions = $xml === false ? [] : $xml->xpath('/CongressSessionDayConvenings/LegislativeDay/SessionDay');
        if (! $sessions) {
            throw new SourceUnavailable('Invalid Senate floor schedule.');
        }

        $days = [];
        foreach ($sessions as $session) {
            $date = $this->date((string) $session->ConveneDate);
            $days[$date] = $this->day($date);
        }
        // Older projections are superseded by the latest announcement.
        $next = (string) end($sessions)->NextConveneDate;
        if ($next !== '') {
            $date = $this->date($next);
            $days[$date] = $this->day($date);
        }

        $today = CarbonImmutable::today('America/New_York');
        if ($today->month === 12 || $today->month === 1) {
            $year = $today->month === 12 ? $today->year + 1 : $today->year;
            $schedule = $this->client->openingSchedule($year);
            if ($schedule !== null) {
                $annual = simplexml_load_string($schedule, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                if ($annual === false || (int) $annual->year !== $year) {
                    throw new SourceUnavailable('Invalid tentative Senate schedule.');
                }
                // Most ranges are recesses. Only an explicit convening is a session day.
                foreach ($annual->dates->date as $period) {
                    if (strcasecmp(trim((string) $period->note), 'Convene') === 0) {
                        $date = $this->date((string) $period->beginDate);
                        $days[$date] ??= $this->day($date, tentative: true);
                    }
                }
            }
        }
        ksort($days);

        return new ChamberSessionDayCollection(array_values($days));
    }

    private function date(string $value): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T|$)/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new SourceUnavailable('Invalid Senate convening date.');
        }

        return substr($value, 0, 10);
    }

    private function day(string $date, bool $tentative = false): ChamberSessionDay
    {
        return new ChamberSessionDay([
            'identifier' => SourceIdentifier::qualify('congress', 'session-day', 'senate', $date),
            'chamber' => Chamber::Senate, 'date' => $date,
            'voting_day' => null, 'tentative' => $tentative,
            'url' => $tentative
                ? 'https://www.senate.gov/legislative/'.substr($date, 0, 4).'_schedule.htm'
                : 'https://www.senate.gov/legislative/legislative_home.htm',
        ]);
    }
}
