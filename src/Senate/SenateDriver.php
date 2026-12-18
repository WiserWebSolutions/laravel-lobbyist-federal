<?php

namespace WiserWebSolutions\Lobbyist\Senate;

use Carbon\CarbonInterface;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Contracts\Providers\ChamberSessionScheduleProvider;
use WiserWebSolutions\Lobbyist\Contracts\Providers\CommitteeAssignmentLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\ContextualVoteLookup;
use WiserWebSolutions\Lobbyist\Contracts\Providers\VoteLookup;
use WiserWebSolutions\Lobbyist\Data\ChamberSessionDayCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeAssignmentCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeCollection;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\Exceptions\UnsupportedOperationException;
use WiserWebSolutions\Lobbyist\Senate\Support\SenateCalendar;
use WiserWebSolutions\Lobbyist\Senate\Support\SenateClient;
use WiserWebSolutions\Lobbyist\Senate\Support\SenateCommitteeRoster;
use WiserWebSolutions\Lobbyist\Senate\Support\SenateVoteMapper;
use WiserWebSolutions\Lobbyist\Support\AbstractDriver;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\Xml;

class SenateDriver extends AbstractDriver implements ChamberSessionScheduleProvider, CommitteeAssignmentLookup, ContextualVoteLookup, VoteLookup
{
    protected string $provider = 'senate.gov';

    public function __construct(private readonly SenateClient $client)
    {
        $this->setStateContext('US');
    }

    public function chamberSessionDays(): ChamberSessionDayCollection
    {
        return (new SenateCalendar($this->client))->sessionDays();
    }

    public function jurisdictions(): array
    {
        return ['US'];
    }

    public function setStateContext(string $state): static
    {
        if (! $this->supportsJurisdiction($state)) {
            throw new RuntimeException('The official Senate driver serves the US federal jurisdiction only.');
        }

        return parent::setStateContext($state);
    }

    public function committeeAssignmentsFor(CommitteeCollection $committees): CommitteeAssignmentCollection
    {
        return (new SenateCommitteeRoster($this->client))->assignments($committees);
    }

    public function vote(string|int $identifier): Vote
    {
        return $this->voteForBill((string) $identifier);
    }

    public function voteForBill(string $identifier, ?string $billId = null, ?CarbonInterface $votedOn = null): Vote
    {
        [$congress, $session, $chamber, $roll] = FederalIdentity::voteParts($identifier);
        if ($chamber !== 'senate') {
            throw UnsupportedOperationException::for($this, 'House roll-call positions');
        }
        $url = 'https://www.senate.gov/legislative/LIS/roll_call_votes/vote'.$congress.$session.'/vote_'.$congress.'_'.$session.'_'.str_pad((string) $roll, 5, '0', STR_PAD_LEFT).'.xml';
        $xml = $this->client->publicDocument($url);
        if ($congress !== FederalIdentity::currentCongress()) {
            throw new SourceUnavailable('Senate.gov does not provide a historical Bioguide crosswalk for this Congress.');
        }
        $members = Xml::xmlArray($this->client->publicDocument('https://www.senate.gov/general/contact_information/senators_cfm.xml', cached: true));
        $roster = array_map(fn (array $member): array => ['bioguideId' => $member['bioguide_id'] ?? null,
            'lastName' => $member['last_name'] ?? '', 'terms' => [['chamber' => 'Senate', 'congress' => $congress, 'stateCode' => $member['state'] ?? '']]], Xml::items($members, 'member'));

        return SenateVoteMapper::fromXml($xml, $identifier, $url, $billId, $roster);
    }
}
