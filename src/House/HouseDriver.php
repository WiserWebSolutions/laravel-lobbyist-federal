<?php

namespace WiserWebSolutions\Lobbyist\House;

use Carbon\CarbonInterface;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Contracts\Providers\ChamberSessionScheduleProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\CommitteeAssignmentLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\CommitteeAssignmentProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\CommitteeProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\ContextualVoteLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\FloorCalendarProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\VoteLookup;
use WiserWebSolutions\Lobbyist\Data\ChamberSessionDayCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeAssignmentCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeCollection;
use WiserWebSolutions\Lobbyist\Data\FloorCalendarEntryCollection;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Exceptions\UnsupportedOperationException;
use WiserWebSolutions\Lobbyist\House\Support\HouseCalendar;
use WiserWebSolutions\Lobbyist\House\Support\HouseClient;
use WiserWebSolutions\Lobbyist\House\Support\HouseCommitteeRoster;
use WiserWebSolutions\Lobbyist\House\Support\HouseVoteMapper;
use WiserWebSolutions\Lobbyist\Support\AbstractDriver;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;

class HouseDriver extends AbstractDriver implements ChamberSessionScheduleProvider, CommitteeAssignmentLookup, CommitteeAssignmentProvider, CommitteeProvider, ContextualVoteLookup, FloorCalendarProvider, VoteLookup
{
    protected string $provider = 'clerk.house.gov';

    public function __construct(private readonly HouseClient $client)
    {
        $this->setStateContext('US');
    }

    public function chamberSessionDays(): ChamberSessionDayCollection
    {
        return (new HouseCalendar($this->client))->sessionDays();
    }

    public function floorCalendarEntries(): FloorCalendarEntryCollection
    {
        return (new HouseCalendar($this->client))->floorEntries();
    }

    public function jurisdictions(): array
    {
        return ['US'];
    }

    public function setStateContext(string $state): static
    {
        if (! $this->supportsJurisdiction($state)) {
            throw new RuntimeException('The official House driver serves the US federal jurisdiction only.');
        }

        return parent::setStateContext($state);
    }

    public function committeeAssignmentsFor(CommitteeCollection $committees): CommitteeAssignmentCollection
    {
        return (new HouseCommitteeRoster($this->client))->assignments($committees);
    }

    public function vote(string|int $identifier): Vote
    {
        return $this->voteForBill((string) $identifier);
    }

    public function voteForBill(string $identifier, ?string $billId = null, ?CarbonInterface $votedOn = null): Vote
    {
        [$congress, $session, $chamber, $roll] = FederalIdentity::voteParts($identifier);
        if ($chamber !== 'house') {
            throw UnsupportedOperationException::for($this, 'Senate roll-call positions');
        }
        $year = 1789 + ($congress - 1) * 2 + $session - 1;
        $url = 'https://clerk.house.gov/evs/'.$year.'/roll'.str_pad((string) $roll, 3, '0', STR_PAD_LEFT).'.xml';
        $xml = $this->client->publicDocument($url);
        $roster = [];

        return HouseVoteMapper::fromXml($xml, $identifier, $url, $billId, $roster);
    }

    public function committees(): CommitteeCollection
    {
        return (new HouseCommitteeRoster($this->client))->supplementCommittees(new CommitteeCollection([]));
    }

    public function committeeAssignments(): CommitteeAssignmentCollection
    {
        return $this->committeeAssignmentsFor($this->committees());
    }
}
