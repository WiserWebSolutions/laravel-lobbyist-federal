<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Support;

use WiserWebSolutions\Lobbyist\Data\FloorCalendarEntry;
use WiserWebSolutions\Lobbyist\Data\FloorCalendarEntryCollection;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;

final class GovinfoCalendar
{
    public function __construct(private readonly GovinfoClient $client) {}

    public function senateFloorEntries(): FloorCalendarEntryCollection
    {
        $congress = FederalIdentity::currentCongress();
        $feed = $this->client->publicDocument('https://www.govinfo.gov/rss/ccal.xml');
        $xml = simplexml_load_string($feed, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || ! isset($xml->channel->item)) {
            throw new SourceUnavailable('Invalid congressional calendar feed.');
        }
        $issues = [];
        $previousCongress = false;
        foreach ($xml->channel->item as $item) {
            $id = (string) $item->guid;
            if (! preg_match('/^CCAL-(\d+)scal-\d{4}-\d{2}-\d{2}$/D', $id, $matches)) {
                continue;
            }
            if ((int) $matches[1] === $congress) {
                $issues[] = $id;
            } elseif ((int) $matches[1] === $congress - 1) {
                $previousCongress = true;
            }
        }
        if ($issues === []) {
            // General Orders expire when a new Congress convenes.
            if ($previousCongress) {
                return new FloorCalendarEntryCollection;
            }

            throw new SourceUnavailable('No daily Senate Calendar of Business for the current Congress.');
        }

        $issue = max($issues);
        $metadata = $this->client->publicDocument("https://www.govinfo.gov/metadata/pkg/{$issue}/mods.xml");
        $mods = simplexml_load_string($metadata, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($mods === false) {
            throw new SourceUnavailable('Invalid Senate calendar metadata.');
        }
        $mods->registerXPathNamespace('m', 'http://www.loc.gov/mods/v3');
        if ((string) ($mods->xpath('/m:mods/m:extension/m:accessId')[0] ?? '') !== $issue) {
            throw new SourceUnavailable('Mismatched Senate calendar metadata.');
        }

        // The cross index lists measures themselves, excluding citations in other sections.
        $index = $mods->xpath('/m:mods/m:relatedItem/m:extension[starts-with(m:section,"Cross Index of General Orders")]');
        if (! $index) {
            throw new SourceUnavailable('Missing Senate General Orders index.');
        }

        $entries = [];
        foreach ($index[0]->bill as $bill) {
            if ((int) $bill['congress'] !== $congress) {
                continue;
            }
            $type = strtoupper((string) $bill['type']);
            $number = (string) $bill['number'];
            if (! in_array(strtolower($type), FederalIdentity::TYPES, true) || ! ctype_digit($number) || (int) $number < 1) {
                throw new SourceUnavailable('Invalid Senate calendar measure.');
            }
            $id = FederalIdentity::billId($congress, $type, $number);
            $entries[$id] = new FloorCalendarEntry(
                chamber: Chamber::Senate,
                designator: $type.$number,
                calendar: 'general-orders',
                billId: $id,
                category: 'Eligible for consideration',
                url: 'https://www.govinfo.gov/app/details/'.$issue,
            );
        }

        return new FloorCalendarEntryCollection(array_values($entries));
    }
}
