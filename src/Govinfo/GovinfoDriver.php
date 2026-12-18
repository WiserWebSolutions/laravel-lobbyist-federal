<?php

namespace WiserWebSolutions\Lobbyist\Govinfo;

use Carbon\CarbonInterface;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Contracts\DatasetArchive;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillDocumentProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillTextHistoryLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillTextLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillTextVersionLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\BillVoteProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\ContextualVoteLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\DatasetLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\DatasetProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\DocumentContentLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\FloorCalendarProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\SessionProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\VoteLookup;
use WiserWebSolutions\Lobbyist\Data\Bill;
use WiserWebSolutions\Lobbyist\Data\BillDocuments;
use WiserWebSolutions\Lobbyist\Data\BillText;
use WiserWebSolutions\Lobbyist\Data\BillTextCollection;
use WiserWebSolutions\Lobbyist\Data\Dataset;
use WiserWebSolutions\Lobbyist\Data\DatasetCollection;
use WiserWebSolutions\Lobbyist\Data\FloorCalendarEntryCollection;
use WiserWebSolutions\Lobbyist\Data\SessionCollection;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Data\VoteCollection;
use WiserWebSolutions\Lobbyist\Enums\BillDocumentType;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Exceptions\UnsupportedOperationException;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoArchive;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoCalendar;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoClient;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoMapper;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoVoteSource;
use WiserWebSolutions\Lobbyist\Support\AbstractDriver;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;

class GovinfoDriver extends AbstractDriver implements BillDocumentProvider, BillLookup, BillTextHistoryLookup, BillTextLookup, BillTextVersionLookup, BillVoteProvider, ContextualVoteLookup, DatasetLookup, DatasetProvider, DocumentContentLookup, FloorCalendarProvider, SessionProvider, VoteLookup
{
    protected string $provider = 'govinfo.gov';

    public function __construct(private readonly GovinfoClient $client)
    {
        $this->setStateContext('US');
    }

    public function floorCalendarEntries(): FloorCalendarEntryCollection
    {
        return (new GovinfoCalendar($this->client))->senateFloorEntries();
    }

    public function jurisdictions(): array
    {
        return ['US'];
    }

    public function setStateContext(string $state): static
    {
        if (! $this->supportsJurisdiction($state)) {
            throw new RuntimeException('The GovInfo driver serves the US federal jurisdiction only.');
        }

        return parent::setStateContext($state);
    }

    public function dataset(Dataset|int|string $session): DatasetArchive
    {
        $dataset = $session instanceof Dataset ? $session : $this->datasetMetadata((int) preg_replace('/^congress:session:/', '', (string) $session));

        return new GovinfoArchive($dataset, $this->client);
    }

    public function bill(string|int $identifier): Bill
    {
        [$congress, $type, $number] = FederalIdentity::billParts((string) $identifier);

        return GovinfoMapper::billFromXml($this->client->publicDocument('https://www.govinfo.gov/bulkdata/BILLSTATUS/'.$congress.'/'.$type.'/BILLSTATUS-'.$congress.$type.$number.'.xml'));
    }

    public function documentContent(string $url): string
    {
        return $this->client->publicDocument($url);
    }

    public function voteForBill(string $identifier, ?string $billId = null, ?CarbonInterface $votedOn = null): Vote
    {
        [$congress, $session, $chamber, $roll] = FederalIdentity::voteParts($identifier);
        if ($chamber !== 'senate') {
            throw UnsupportedOperationException::for($this, 'House roll-call positions');
        }

        $officialUrl = 'https://www.senate.gov/legislative/LIS/roll_call_votes/vote'.$congress.$session.'/vote_'.$congress.'_'.$session.'_'.str_pad((string) $roll, 5, '0', STR_PAD_LEFT).'.xml';

        return (new GovinfoVoteSource($this->client))->vote($congress, $session, $roll, $identifier, $officialUrl, $billId, $votedOn);
    }

    public function datasetMetadata(int $congress): Dataset
    {
        if ($congress < 108 || $congress > GovinfoMapper::currentCongress()) {
            throw new RuntimeException('Bulk bill status coverage requires a Congress from 108 through the current Congress.');
        }
        $session = GovinfoMapper::session($congress);

        return new Dataset(['session_id' => $congress, 'session_name' => $session->name, 'state' => StateEnum::US,
            'year_start' => $session->meta['year_start'], 'year_end' => $session->meta['year_end'],
            'hash' => null, 'source' => 'govinfo', 'raw' => $session->meta]);
    }

    public function datasets(): DatasetCollection
    {
        return new DatasetCollection(array_map($this->datasetMetadata(...), range(GovinfoMapper::currentCongress(), 108)));
    }

    public function sessions(): SessionCollection
    {
        return new SessionCollection(array_map(GovinfoMapper::session(...), range(GovinfoMapper::currentCongress(), 108)));
    }

    public function billDocuments(Bill|int|string $bill): BillDocuments
    {
        $bill = $bill instanceof Bill ? $bill : $this->bill($bill);

        return BillDocuments::forBill($bill,
            [BillDocumentType::OfficialSummary],
            'GovInfo BILLSTATUS provides official summaries. This source does not provide a comprehensive Dear Colleague letter feed.');
    }

    public function billTextHistory(string|int $identifier): BillTextCollection
    {
        return $this->bill($identifier)->texts();
    }

    public function billText(string|int $identifier): BillText
    {
        $text = $this->bill($identifier)->texts()->latest();
        if ($text === null) {
            throw new RuntimeException('This federal measure has no published text.');
        }

        return $this->billTextVersion($text->id);
    }

    public function billTextVersion(string|int $textId): BillText
    {
        $package = preg_replace('/^congress:text:/', '', (string) $textId);
        if (! preg_match('/^BILLS-(\\d+)(hr|s|hres|sres|hjres|sjres|hconres|sconres)(\\d+)([a-z]+)$/', $package, $match)) {
            throw new RuntimeException('Invalid federal text identifier.');
        }
        $url = 'https://www.govinfo.gov/content/pkg/'.$package.'/xml/'.$package.'.xml';

        return new BillText(['id' => $textId, 'bill_id' => GovinfoMapper::billId((int) $match[1], $match[2], $match[3]),
            'mime' => 'application/xml', 'url' => $url, 'content' => $this->client->publicDocument($url)]);
    }

    public function votesForBill(string|int $identifier): VoteCollection
    {
        return $this->bill($identifier)->votes();
    }

    public function vote(string|int $identifier): Vote
    {
        return $this->voteForBill((string) $identifier);
    }
}
