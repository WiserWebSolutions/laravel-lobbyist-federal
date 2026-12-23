<?php

namespace WiserWebSolutions\Lobbyist\Federal\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use WiserWebSolutions\Lobbyist\Contracts\Capability;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\Govinfo\GovinfoDriver;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoClient;
use WiserWebSolutions\Lobbyist\House\HouseDriver;
use WiserWebSolutions\Lobbyist\House\Support\HouseClient;
use WiserWebSolutions\Lobbyist\Senate\SenateDriver;
use WiserWebSolutions\Lobbyist\Senate\Support\SenateClient;
use WiserWebSolutions\Lobbyist\Testing\AssertsDriverContract;

class CalendarTest extends TestCase
{
    use AssertsDriverContract;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00', 'America/New_York'));
        Http::preventStrayRequests();
    }

    public function test_only_the_responsible_drivers_advertise_the_calendar_contracts(): void
    {
        $house = new HouseDriver(new HouseClient);
        $senate = new SenateDriver(new SenateClient);
        $govinfo = new GovinfoDriver(new GovinfoClient([]));
        foreach ([$house, $senate, $govinfo] as $driver) {
            $this->assertDriverContract($driver);
        }
        $this->assertTrue($house->supports(Capability::ListFloorCalendarEntries));
        $this->assertTrue($house->supports(Capability::ListChamberSessionDays));
        $this->assertFalse($senate->supports(Capability::ListFloorCalendarEntries));
        $this->assertFalse($govinfo->supports(Capability::ListChamberSessionDays));
    }

    public function test_house_calendar_ignores_cancellations_holidays_and_travel(): void
    {
        $events = '';
        foreach (['Vote Day', 'Pro Forma Session', 'Canceled Vote Day', 'Travel Day', 'Added Vote Day', 'Federal Holiday,Holiday'] as $i => $category) {
            $date = 20261218 + $i;
            $events .= "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:{$date}\r\nCATEGORIES:{$category}\r\nSTATUS:CONFIRMED\r\nEND:VEVENT\r\n";
        }
        Http::fake(['https://votingdays.house.gov/voting-days.ics' => Http::response("BEGIN:VCALENDAR\r\n{$events}END:VCALENDAR\r\n")]);

        $days = (new HouseDriver(new HouseClient))->chamberSessionDays();
        Http::assertSent(fn ($request) => str_starts_with($request->header('User-Agent')[0] ?? '', 'Laravel-Lobbyist-Federal/')
            && str_ends_with($request->header('User-Agent')[0], ' (+https://github.com/WiserWebSolutions/laravel-lobbyist-federal)')
            && ! $request->hasHeader('From')
        );

        $this->assertSame([true, false, true], $days->pluck('votingDay')->all());
        $this->assertSame('2026-12-22', $days->last()->date->toDateString());
    }

    public function test_provider_settings_override_the_federal_identity(): void
    {
        Http::fake(['https://www.senate.gov/*' => Http::response('document')]);
        $client = new SenateClient(['user_agent' => 'Example/1.0', 'contact_email' => 'data@example.com']);
        $client->publicDocument('https://www.senate.gov/document');

        Http::assertSent(fn ($request) => $request->header('User-Agent') === ['Example/1.0']
            && $request->header('From') === ['data@example.com']
        );
    }

    public function test_house_weekly_xml_uses_the_considering_chamber_and_ignores_removed_or_unnumbered_bills(): void
    {
        Http::fake([
            'https://docs.house.gov/floor/' => Http::response('<a href="Download.aspx?file=/billsthisweek/20261214/20261214.xml">XML</a>'),
            'https://docs.house.gov/billsthisweek/20261214/20261214.xml' => Http::response(<<<'XML'
                <floorschedule congress-num="119" week-date="2026-12-14"><category><floor-items>
                    <floor-item><legis-num>House Amendment to S.J. Res. 11</legis-num><floor-text>Schools</floor-text></floor-item>
                    <floor-item remove-date="2026-12-17"><legis-num>H.R. 5</legis-num></floor-item>
                    <floor-item><legis-num>H. Res. ___</legis-num></floor-item>
                </floor-items></category></floorschedule>
                XML),
        ]);

        $driver = new HouseDriver(new HouseClient);
        $entry = $driver->floorCalendarEntries()->sole();

        $this->assertSame('congress:bill:119:sjres:11', $entry->billId);
        $this->assertSame('house', $entry->chamber->value);
        $this->assertSame('Schools', $entry->title);
        $this->travel(3)->days();
        $this->assertCount(0, $driver->floorCalendarEntries());
    }

    public function test_senate_reports_the_latest_next_meeting_and_explicit_tentative_dates_only(): void
    {
        Http::fake([
            'https://www.senate.gov/legislative/schedule/floor_schedule.xml' => Http::response(<<<'XML'
                <CongressSessionDayConvenings><LegislativeDay>
                    <SessionDay><ConveneDate>2026-12-15</ConveneDate><NextConveneDate>2026-12-19</NextConveneDate></SessionDay>
                    <SessionDay><ConveneDate>2026-12-17</ConveneDate><NextConveneDate>2026-12-18T10:00:00-05:00</NextConveneDate></SessionDay>
                </LegislativeDay></CongressSessionDayConvenings>
                XML),
            'https://www.senate.gov/legislative/2027_schedule.xml' => Http::response(<<<'XML'
                <schedule><year>2027</year><dates>
                    <date><beginDate>2027-01-01</beginDate><note>Holiday</note></date>
                    <date><beginDate>2027-01-03</beginDate><note>Convene</note></date>
                </dates></schedule>
                XML),
        ]);

        $days = (new SenateDriver(new SenateClient))->chamberSessionDays()->upcoming();

        $this->assertSame([false, true], $days->pluck('tentative')->all());
        $this->assertSame('2027-01-03', $days->last()->date->toDateString());
        $this->assertNull($days->first()->votingDay);
    }

    public function test_latest_senate_index_excludes_unrelated_references_and_prior_congresses(): void
    {
        Http::fake([
            'https://www.govinfo.gov/rss/ccal.xml' => Http::response(<<<'XML'
                <rss><channel>
                    <item><guid>CCAL-119scal-2026-12-18</guid></item>
                    <item><guid>CCAL-119scal-2026-12-11</guid></item>
                    <item><guid>CCAL-119hcal-2026-12-19</guid></item>
                </channel></rss>
                XML),
            'https://www.govinfo.gov/metadata/pkg/CCAL-119scal-2026-12-18/mods.xml' => Http::response(<<<'XML'
                <mods xmlns="http://www.loc.gov/mods/v3">
                    <extension/><extension><accessId>CCAL-119scal-2026-12-18</accessId></extension>
                    <relatedItem><extension><section>Other</section><bill congress="119" type="HR" number="1"/></extension></relatedItem>
                    <relatedItem><extension><section>Cross Index of General Orders Measures With Corresponding Order Numbers</section>
                        <bill congress="119" type="HR" number="21"/><bill congress="118" type="S" number="31"/>
                    </extension></relatedItem>
                </mods>
                XML),
        ]);

        $entry = (new GovinfoDriver(new GovinfoClient([])))->floorCalendarEntries()->sole();

        $this->assertSame('congress:bill:119:hr:21', $entry->billId);
        $this->assertSame('senate', $entry->chamber->value);
        $this->assertSame('Eligible for consideration', $entry->category);
    }

    public function test_expired_general_orders_do_not_carry_over_to_a_new_congress(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-03 12:01', 'America/New_York'));
        Http::fake([
            'https://www.govinfo.gov/rss/ccal.xml' => Http::response(
                '<rss><channel><item><guid>CCAL-119scal-2026-12-18</guid></item></channel></rss>'
            ),
        ]);

        $this->assertCount(0, (new GovinfoDriver(new GovinfoClient([])))->floorCalendarEntries());
    }

    public function test_unrecognized_calendar_is_not_treated_as_an_empty_snapshot(): void
    {
        Http::fake(['https://votingdays.house.gov/voting-days.ics' => Http::response('<html>Maintenance</html>')]);

        $this->expectException(SourceUnavailable::class);
        (new HouseDriver(new HouseClient))->chamberSessionDays();
    }

    public function test_an_unpublished_annual_schedule_does_not_hide_the_next_senate_session(): void
    {
        Http::fake([
            'https://www.senate.gov/legislative/schedule/floor_schedule.xml' => Http::response(
                '<CongressSessionDayConvenings><LegislativeDay><SessionDay><ConveneDate>2026-12-17</ConveneDate><NextConveneDate>2026-12-21</NextConveneDate></SessionDay></LegislativeDay></CongressSessionDayConvenings>'
            ),
            'https://www.senate.gov/legislative/2027_schedule.xml' => Http::response('', 302, ['Location' => 'https://www.senate.gov/pagelayout/general/one_item_and_teasers/file_not_found.htm']),
        ]);

        $day = (new SenateDriver(new SenateClient))->chamberSessionDays()->upcoming()->sole();

        $this->assertSame('2026-12-21', $day->date->toDateString());
    }
}
