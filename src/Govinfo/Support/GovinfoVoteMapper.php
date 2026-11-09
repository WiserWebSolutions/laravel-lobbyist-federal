<?php

namespace WiserWebSolutions\Lobbyist\Govinfo\Support;

use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Data\VoteCast;
use WiserWebSolutions\Lobbyist\Enums\VotePosition;
use WiserWebSolutions\Lobbyist\Govinfo\Exceptions\GovinfoVoteNotAvailable;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;

final class GovinfoVoteMapper
{
    public static function fromMods(string $xml, int $congress, int $session, int $roll, string $identifier, string $url,
        string $officialUrl, ?string $billId = null, ?CarbonInterface $votedOn = null, ?string $granuleId = null): ?Vote
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadXML($xml, LIBXML_NONET)) {
                throw new RuntimeException('GovInfo returned invalid Congressional Record metadata.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $root = '/*[local-name()="mods"]';
        if ($granuleId !== null && ! preg_match('/^CREC-[0-9]{4}-[0-9]{2}-[0-9]{2}-[A-Za-z0-9-]+$/', $granuleId)) {
            throw new RuntimeException('Invalid Congressional Record granule identifier.');
        }
        $host = $granuleId === null
            ? $root.'/*[local-name()="relatedItem"][@type="host"]/*[local-name()="extension"]'
            : $root.'/*[local-name()="extension"][*[local-name()="congress"] and *[local-name()="session"]]';
        if ((int) self::text($xpath, $host.'/*[local-name()="congress"]') !== $congress
            || (int) self::text($xpath, $host.'/*[local-name()="session"]') !== $session) {
            return null;
        }
        $records = self::nodes($xpath, $granuleId === null ? $root : $root.'/*[local-name()="relatedItem"][@type="constituent"][@ID="id-'.$granuleId.'"]');
        if (count($records) !== 1) {
            return null;
        }
        $record = $records[0];
        $matches = array_values(array_filter(self::nodes($xpath, './*[local-name()="extension"]/*[local-name()="congVote"]', $record),
            fn (DOMElement $vote): bool => strtoupper($vote->getAttribute('chamber')) === 'SENATE'
                && (int) $vote->getAttribute('congress') === $congress && (int) $vote->getAttribute('number') === $roll));
        if ($matches === []) {
            return null;
        }
        if (count($matches) !== 1) {
            throw new GovinfoVoteNotAvailable($identifier, 'the metadata contains multiple conflicting vote blocks.');
        }
        $vote = $matches[0];
        $published = [];
        foreach (['yea' => 'yescount', 'nay' => 'nocount', 'not_voting' => 'nvcount', 'present' => 'presentcount'] as $kind => $attribute) {
            $value = $vote->getAttribute($attribute);
            if ($value === '' && in_array($kind, ['yea', 'nay'], true)) {
                throw new GovinfoVoteNotAvailable($identifier, 'published vote totals are missing.');
            }
            if ($value !== '' && ! ctype_digit($value)) {
                throw new GovinfoVoteNotAvailable($identifier, 'published vote totals are invalid.');
            }
            $published[$kind] = $value === '' ? 0 : (int) $value;
        }
        $positions = [];
        $actual = array_fill_keys(array_keys($published), 0);
        foreach (self::nodes($xpath, './*[local-name()="congMember"]', $vote) as $member) {
            $bioguide = $member->getAttribute('bioGuideId');
            $position = match (strtoupper(trim($member->getAttribute('role')))) {
                'VOTED YES' => VotePosition::Yea, 'VOTED NO' => VotePosition::Nay,
                'NOT VOTING - NV', 'NOT VOTING' => VotePosition::NotVoting,
                'VOTED PRESENT', 'PRESENT - P', 'PRESENT' => VotePosition::Present,
                default => null,
            };
            if (! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide) || $position === null
                || $member->getAttribute('chamber') !== 'S' || (int) $member->getAttribute('congress') !== $congress) {
                throw new GovinfoVoteNotAvailable($identifier, 'a published member position cannot be identified.');
            }
            $id = FederalIdentity::memberId($bioguide);
            if (isset($positions[$id])) {
                throw new GovinfoVoteNotAvailable($identifier, 'a member occurs more than once in this vote.');
            }
            $positions[$id] = new VoteCast(['legislator_id' => $id, 'position' => $position,
                'name' => self::text($xpath, './*[local-name()="name"][@type="authority-fnf"]', $member)]);
            $actual[$position->value]++;
        }
        if ($positions === [] || $actual !== $published) {
            throw new GovinfoVoteNotAvailable($identifier, 'member positions do not reconcile to the published totals.');
        }
        $date = self::text($xpath, './*[local-name()="extension"]/*[local-name()="granuleDate"]', $record);
        if (! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date)) {
            throw new GovinfoVoteNotAvailable($identifier, 'the Congressional Record date is missing.');
        }
        $result = self::text($xpath, './*[local-name()="result"]', $vote);
        $title = self::text($xpath, './*[local-name()="dailyDigestCategory2"]', $vote)
            ?: self::text($xpath, './*[local-name()="titleInfo"]/*[local-name()="title"]', $record);
        $hash = hash('sha256', $xml);

        return new Vote(['id' => $identifier, 'bill_id' => $billId, 'chamber' => 'senate',
            'date' => $votedOn?->toDateString() ?? $date, 'description' => $title ?: 'Senate roll call '.$roll,
            'yea' => $published['yea'], 'nay' => $published['nay'], 'nv' => $published['not_voting'],
            'present' => $published['present'], 'absent' => null, 'passed' => self::passed($result), 'url' => $url,
            'positions' => array_values($positions), 'source' => 'govinfo', 'source_hash' => $hash,
            'raw' => ['source' => 'govinfo', 'source_label' => 'GovInfo — Congressional Record', 'data_source' => 'api.govinfo.gov',
                'source_url' => $url, 'official_source_url' => $officialUrl, 'source_hash' => $hash,
                'positions_complete' => true, 'total' => array_sum($published), 'result' => $result,
                'metadata_scope' => $granuleId === null ? 'granule' : 'package',
                'record_date' => $date, 'date_source' => $votedOn === null ? 'congressional_record' : 'congress_recorded_vote']]);
    }

    private static function passed(string $result): ?bool
    {
        if (preg_match('/(?:motion|amendment|resolution|bill|nomination).{0,60}?(?:was |is )?(?:rejected|not agreed to|not confirmed|not passed)/i', $result)) {
            return false;
        }
        if (preg_match('/(?:motion|amendment|resolution).{0,30}?(?:is |was )agreed to|(?:bill|resolution).{0,30}?(?:is |was )passed|nomination.{0,30}?(?:is |was )confirmed/i', $result)) {
            return true;
        }

        return null;
    }

    /** @return list<DOMElement> */
    private static function nodes(DOMXPath $xpath, string $expression, ?DOMNode $context = null): array
    {
        $nodes = $xpath->query($expression, $context);
        if ($nodes === false) {
            throw new RuntimeException('Cannot read official Congressional Record metadata.');
        }
        $elements = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    private static function text(DOMXPath $xpath, string $expression, ?DOMNode $context = null): string
    {
        $node = self::nodes($xpath, $expression, $context)[0] ?? null;

        return $node === null ? '' : trim(preg_replace('/\s+/', ' ', $node->textContent) ?? '');
    }
}
