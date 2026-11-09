<?php

namespace WiserWebSolutions\Lobbyist\Congress;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\LazyCollection;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Congress\Support\CongressClient;
use WiserWebSolutions\Lobbyist\Congress\Support\CongressMapper;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillDocumentProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillTextHistoryLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillUpdateProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillVoteProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\CommitteeMeetingStreamProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\CommitteeProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\LegislatorProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\RepresentativeLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\SessionLegislatorProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\SessionProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\SponsoredBillProvider;
use WiserWebSolutions\Lobbyist\Data\Bill;
use WiserWebSolutions\Lobbyist\Data\BillCollection;
use WiserWebSolutions\Lobbyist\Data\BillDocuments;
use WiserWebSolutions\Lobbyist\Data\BillTextCollection;
use WiserWebSolutions\Lobbyist\Data\Committee;
use WiserWebSolutions\Lobbyist\Data\CommitteeCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeMeeting;
use WiserWebSolutions\Lobbyist\Data\CommitteeMeetingCollection;
use WiserWebSolutions\Lobbyist\Data\Legislator;
use WiserWebSolutions\Lobbyist\Data\LegislatorCollection;
use WiserWebSolutions\Lobbyist\Data\SessionCollection;
use WiserWebSolutions\Lobbyist\Data\VoteCollection;
use WiserWebSolutions\Lobbyist\Enums\BillDocumentType;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Support\AbstractDriver;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;

class CongressDriver extends AbstractDriver implements BillDocumentProvider, BillLookup, BillProvider, BillTextHistoryLookup, BillUpdateProvider, BillVoteProvider, CommitteeMeetingStreamProvider, CommitteeProvider, LegislatorProvider, RepresentativeLookup, SessionLegislatorProvider, SessionProvider, SponsoredBillProvider
{
    protected string $provider = 'congress.gov';

    public function jurisdictions(): array
    {
        return ['US'];
    }

    /** @var array<int, list<array<string, mixed>>> */
    private array $rosters = [];

    public function __construct(private readonly CongressClient $client)
    {
        $this->setStateContext('US');
    }

    public function setStateContext(string $state): static
    {
        if (strtoupper(trim($state)) !== 'US') {
            throw new RuntimeException('The Congress driver serves the US federal jurisdiction only.');
        }

        return parent::setStateContext($state);
    }

    public function hasApiKey(): bool
    {
        return $this->client->hasKey();
    }

    public function billDocuments(Bill|int|string $bill): BillDocuments
    {
        $bill = $bill instanceof Bill ? $bill : $this->bill($bill);

        return BillDocuments::forBill($bill,
            [BillDocumentType::OfficialSummary],
            'Congress.gov provides official summaries. This source does not provide a comprehensive Dear Colleague letter feed.');
    }

    public function sessions(): SessionCollection
    {
        return new SessionCollection(array_map(CongressMapper::session(...), range(CongressMapper::currentCongress(), 108)));
    }

    public function bills(): BillCollection
    {
        return new BillCollection($this->client->pages('/bill/'.CongressMapper::currentCongress(), 'bills')->map(fn (array $row): Bill => CongressMapper::bill($row, shallow: true))->all());
    }

    public function bill(string|int $identifier): Bill
    {
        [$congress, $type, $number] = $this->billParts((string) $identifier);
        $path = '/bill/'.$congress.'/'.$type.'/'.$number;
        $payload = $this->client->get($path)['bill'] ?? throw new RuntimeException('Congress.gov returned no bill.');
        foreach (['actions', 'cosponsors', 'committees', 'text' => 'textVersions', 'summaries'] as $endpoint => $key) {
            $endpoint = is_int($endpoint) ? $key : $endpoint;
            $payload[$key] = $this->client->pages($path.'/'.$endpoint, $key)->all();
        }

        return CongressMapper::bill($payload);
    }

    public function updatedBills(int|string $sessionId, CarbonInterface $from, CarbonInterface $to): LazyCollection
    {
        $congress = (int) preg_replace('/^congress:session:/', '', (string) $sessionId);

        return $this->client->pages('/bill/'.$congress, 'bills', [
            'fromDateTime' => $from->toIso8601ZuluString(), 'toDateTime' => $to->toIso8601ZuluString(), 'sort' => 'updateDate+asc',
        ])->map(fn (array $row): Bill => CongressMapper::bill($row, shallow: true));
    }

    /** @return list<array<string, mixed>> */
    public function rosterRecords(?int $congress = null): array
    {
        $congress ??= CongressMapper::currentCongress();
        if (isset($this->rosters[$congress])) {
            return $this->rosters[$congress];
        }
        $records = [];
        foreach ($this->client->pages('/member/congress/'.$congress, 'members', ['currentMember' => 'false']) as $summary) {
            $bioguide = (string) ($summary['bioguideId'] ?? '');
            if (! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide)) {
                throw new RuntimeException('Congress.gov returned an invalid member identifier.');
            }
            $records[] = $this->memberRecord($bioguide, (string) ($summary['updateDate'] ?? ''));
        }
        if ($records === []) {
            throw new RuntimeException('Congress.gov returned an empty member roster.');
        }

        return $this->rosters[$congress] = $records;
    }

    /** @return array<string, mixed> */
    private function memberRecord(string $bioguide, string $revision = ''): array
    {
        return Cache::remember('lobbyist-congress:official-member:'.hash('sha256', $bioguide.'|'.$revision), 21600,
            fn (): array => $this->client->get('/member/'.$bioguide)['member'] ?? throw new RuntimeException('Congress.gov returned no member.'));
    }

    public function legislatorsForSession(int|string $sessionId): LegislatorCollection
    {
        $congress = (int) preg_replace('/^congress:session:/', '', (string) $sessionId);

        return new LegislatorCollection(array_map(fn (array $person): Legislator => CongressMapper::member($person, $congress), $this->rosterRecords($congress)));
    }

    public function legislators(): LegislatorCollection
    {
        return $this->legislatorsForSession(CongressMapper::currentCongress());
    }

    public function senators(): LegislatorCollection
    {
        return $this->legislators()->byChamber(Chamber::Senate);
    }

    public function representatives(): LegislatorCollection
    {
        return $this->legislators()->byChamber(Chamber::House);
    }

    public function representative(string|int $identifier): Legislator
    {
        $bioguide = preg_replace('/^congress:member:/', '', (string) $identifier);
        if (! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide)) {
            throw new RuntimeException('Invalid federal member identifier.');
        }

        return CongressMapper::member($this->memberRecord($bioguide));
    }

    public function billTextHistory(string|int $identifier): BillTextCollection
    {
        return $this->bill($identifier)->texts();
    }

    public function votesForBill(string|int $identifier): VoteCollection
    {
        return $this->bill($identifier)->votes();
    }

    public function sponsoredBills(string|int $personId): BillCollection
    {
        $bioguide = preg_replace('/^congress:member:/', '', (string) $personId);

        return new BillCollection($this->client->pages('/member/'.$bioguide.'/sponsored-legislation', 'sponsoredLegislation')->map(fn (array $bill): Bill => CongressMapper::bill($bill, shallow: true))->all());
    }

    public function committees(): CommitteeCollection
    {
        $congress = CongressMapper::currentCongress();
        $records = Cache::remember('lobbyist-congress:official-committees:'.$congress, 1800,
            fn (): array => $this->client->pages('/committee/'.$congress, 'committees')->all());
        $committees = [];
        foreach ($records as $record) {
            $code = strtolower($record['systemCode']);
            $id = SourceIdentifier::qualify('congress', 'committee', $code);
            $parent = $record['parent']['systemCode'] ?? null;
            $committees[$id] = new Committee(['id' => $id, 'name' => $record['name'], 'chamber' => $record['chamber'], 'state' => StateEnum::US,
                'parent_id' => $parent === null ? null : SourceIdentifier::qualify('congress', 'committee', strtolower($parent)),
                'source' => 'congress', 'data_source' => 'api.congress.gov', 'url' => $record['url'] ?? '']);
            foreach ($record['subcommittees'] ?? [] as $subcommittee) {
                $childId = SourceIdentifier::qualify('congress', 'committee', strtolower($subcommittee['systemCode']));
                $committees[$childId] = new Committee(['id' => $childId, 'name' => $subcommittee['name'], 'chamber' => $record['chamber'],
                    'state' => StateEnum::US, 'parent_id' => $id, 'source' => 'congress', 'data_source' => 'api.congress.gov', 'url' => $subcommittee['url'] ?? '']);
            }
        }
        if ($committees === []) {
            throw new RuntimeException('Congress.gov returned an empty committee list.');
        }

        return new CommitteeCollection(array_values($committees));
    }

    public function committeeMeetings(): CommitteeMeetingCollection
    {
        return new CommitteeMeetingCollection($this->eachCommitteeMeeting()->all());
    }

    /** @return LazyCollection<int, CommitteeMeeting> */
    public function eachCommitteeMeeting(): LazyCollection
    {
        return LazyCollection::make(function (): iterable {

            foreach ($this->client->pages('/committee-meeting/'.CongressMapper::currentCongress(), 'committeeMeetings') as $meeting) {
                $path = '/committee-meeting/'.CongressMapper::currentCongress().'/'.strtolower($meeting['chamber']).'/'.$meeting['eventId'];
                $details = Cache::remember('lobbyist-congress:meeting:'.hash('sha256', $path.($meeting['updateDate'] ?? '')), 21600,
                    fn (): array => $this->client->get($path)['committeeMeeting'] ?? throw new RuntimeException('Congress.gov returned no committee meeting.'));
                $bills = array_map(fn (array $bill): array => ['state' => 'US', 'session_id' => $bill['congress'], 'number' => strtoupper($bill['type']).$bill['number']], CongressMapper::items($details['relatedItems']['bills'] ?? [], 'bill'));
                $date = isset($details['date']) ? CarbonImmutable::parse($details['date'])->setTimezone('America/New_York') : null;
                foreach ($details['committees'] ?? [] as $committee) {
                    yield new CommitteeMeeting(['identifier' => SourceIdentifier::qualify('congress', 'meeting', CongressMapper::currentCongress(), strtolower($meeting['chamber']), $meeting['eventId'], $committee['systemCode']),
                        'committee_id' => SourceIdentifier::qualify('congress', 'committee', $committee['systemCode']),
                        'committee' => $committee['name'] ?? $committee['systemCode'], 'chamber' => strtolower($meeting['chamber']), 'date' => $date?->toDateString(), 'time' => $date?->format('g:i A T'),
                        'status' => $details['meetingStatus'] ?? null,
                        'description' => $details['title'] ?? null, 'location' => $details['location']['building'] ?? null,
                        'bills' => array_column($bills, 'number'), 'bill_references' => $bills, 'source' => 'congress.gov', 'url' => $details['meetingDocuments'][0]['url'] ?? '']);
                }
            }

        });
    }

    /** @return array{int, string, int} */
    private function billParts(string $identifier): array
    {
        if (! preg_match('/^congress:bill:(\\d+):([a-z]+):(\\d+)$/i', $identifier, $match)) {
            throw new RuntimeException('Use a complete federal bill identifier including its Congress.');
        }
        CongressMapper::billId((int) $match[1], $match[2], $match[3]);

        return [(int) $match[1], strtolower($match[2]), (int) $match[3]];
    }
}
