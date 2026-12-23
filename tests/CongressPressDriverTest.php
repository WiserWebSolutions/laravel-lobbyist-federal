<?php

namespace WiserWebSolutions\Lobbyist\Federal\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WiserWebSolutions\Lobbyist\CongressPress\CongressPressDriver;
use WiserWebSolutions\Lobbyist\CongressPress\CongressPressServiceProvider;
use WiserWebSolutions\Lobbyist\Contracts\Capability;
use WiserWebSolutions\Lobbyist\Enums\BillDocumentType;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\LobbyistServiceProvider;
use WiserWebSolutions\Lobbyist\Testing\AssertsDriverContract;

class CongressPressDriverTest extends TestCase
{
    use AssertsDriverContract;

    private const ARCHIVE = 'https://raw.githubusercontent.com/dwillis/congress-press/main/data/2019/2019-02.jsonl';

    private const RELEASE = [
        'url' => 'https://www.example.senate.gov/news/resolution',
        'title' => 'New resolution',
        'date' => '2019-02-28',
        'member' => ['bioguide_id' => 'C000174', 'chamber' => 'House'],
        'text' => "The letter follows:\r\nDear Colleague:\r\nPlease join us in cosponsoring a resolution. See also S. 12.\r\n###\r\nMedia contact",
    ];

    protected function getPackageProviders($app): array
    {
        return [LobbyistServiceProvider::class, CongressPressServiceProvider::class];
    }

    public function test_registered_provider_uses_the_official_publisher_and_keeps_mentions_separate_from_verified_links(): void
    {
        Http::preventStrayRequests();
        config([
            'lobbyist-congress-press.user_agent' => 'Example/1.0',
            'lobbyist-congress-press.contact_email' => 'data@example.com',
        ]);
        $line = json_encode(self::RELEASE);
        Http::fake([self::ARCHIVE => Http::response($line."\n".$line."\n")]);
        $driver = app('lobbyist')->provider('congress-press', 'US');
        $this->assertDriverContract($driver);
        $this->assertTrue($driver->supports(Capability::ListLegislativeMemos));
        $day = CarbonImmutable::parse('2019-02-28');
        $memos = $driver->legislativeMemos(116, Chamber::Senate, $day, $day);
        Http::assertNothingSent();

        $memo = $memos->sole();
        Http::assertSent(fn ($request) => $request->header('User-Agent') === ['Example/1.0']
            && $request->header('From') === ['data@example.com']
        );

        $this->assertSame('congress-press', $memo->provider);
        $this->assertSame(StateEnum::US, $memo->state);
        $this->assertSame('116', $memo->session);
        $this->assertSame(Chamber::Senate, $memo->chamber);
        $this->assertSame('2019-02-28', $memo->document->publishedAt->toDateString());
        $this->assertSame(BillDocumentType::DearColleagueLetter, $memo->document->type);
        $this->assertNull($memo->document->billId);
        $this->assertSame([], $memo->document->authors);
        $this->assertNull($memo->circulatedAt);
        $this->assertSame('congress:member:C000174', $memo->publisherId);
        $this->assertSame([], $memo->members);
        $this->assertSame([], $memo->legislation);
        $this->assertSame("Dear Colleague:\r\nPlease join us in cosponsoring a resolution. See also S. 12.", $memo->document->body);
        Http::assertSentCount(1);
    }

    public function test_house_search_filters_mentions_non_legislative_letters_invalid_sources_and_dates(): void
    {
        Http::preventStrayRequests();
        $house = array_replace(self::RELEASE, [
            'url' => 'https://www.speaker.gov/letter/',
            'text' => "Dear Colleague,\nPlease become an original co-sponsor of our bill.",
        ]);
        $records = [self::RELEASE, $house];
        foreach ([
            ['text' => null],
            ['text' => 'Our dear colleague, please join us in cosponsoring the bill.'],
            ['text' => 'Dear Colleague: Please join us in cosponsoring a briefing.'],
            ['text' => 'Dear Colleague: Please join us for the bill signing.'],
            ['date' => '2019-02-26'],
            ['date' => '2019-02-30'],
            ['date' => null],
        ] as $index => $change) {
            $records[] = array_replace($house, ['url' => 'https://member.house.gov/news/'.$index], $change);
        }
        $records[] = array_replace($house, ['url' => 'https://member.house.gov.example.org/']);
        $records[] = array_replace($house, ['url' => 'https://user@member.house.gov/']);
        Http::fake([
            self::ARCHIVE => Http::response(implode("\n", array_map('json_encode', $records))),
            'https://raw.githubusercontent.com/dwillis/congress-press/main/data/2019/2019-03.jsonl' => Http::response(json_encode(self::RELEASE)),
        ]);

        $memo = (new CongressPressDriver)->legislativeMemos('116', Chamber::House,
            CarbonImmutable::parse('2019-02-27'), CarbonImmutable::parse('2019-03-01'))->sole();

        $this->assertSame(Chamber::House, $memo->chamber);
        $this->assertSame($house['url'], $memo->document->url);
        $this->assertSame($house['text'], $memo->document->body);
        Http::assertSentCount(2);
    }

    public function test_republication_edits_keep_the_same_identity(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::ARCHIVE => Http::sequence()->push(json_encode(self::RELEASE))
            ->push(json_encode(array_replace(self::RELEASE, ['title' => 'Revised title'])))]);
        $day = CarbonImmutable::parse('2019-02-28');
        $memos = (new CongressPressDriver)->legislativeMemos(116, Chamber::Senate, $day, $day);

        $original = $memos->sole();
        $revision = $memos->sole();

        $this->assertSame($original->id, $revision->id);
        $this->assertSame('Revised title', $revision->document->title);
    }

    public function test_wrong_congress_is_rejected_before_network_access(): void
    {
        Http::preventStrayRequests();
        $day = CarbonImmutable::parse('2019-01-02');

        $this->expectException(InvalidArgumentException::class);
        (new CongressPressDriver)->legislativeMemos(116, Chamber::House, $day, $day)->all();
    }

    /** @return array<string, array{int, string}> */
    public static function unavailableArchives(): array
    {
        return [
            'missing month' => [404, 'Not found'],
            'empty response' => [200, ''],
            'unexpected schema' => [200, '{"message":"unavailable"}'],
            'truncated file' => [200, json_encode(self::RELEASE)."\n".'{"url":'],
        ];
    }

    #[DataProvider('unavailableArchives')]
    public function test_archive_failures_are_not_empty_results(int $status, string $body): void
    {
        Http::preventStrayRequests();
        Http::fake([self::ARCHIVE => Http::response($body, $status)]);
        $day = CarbonImmutable::parse('2019-02-28');

        $this->expectException(SourceUnavailable::class);
        (new CongressPressDriver)->legislativeMemos(116, Chamber::Senate, $day, $day)->all();
    }
}
