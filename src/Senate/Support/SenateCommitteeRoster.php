<?php

namespace WiserWebSolutions\Lobbyist\Senate\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use WiserWebSolutions\Lobbyist\Data\Committee;
use WiserWebSolutions\Lobbyist\Data\CommitteeAssignment;
use WiserWebSolutions\Lobbyist\Data\CommitteeAssignmentCollection;
use WiserWebSolutions\Lobbyist\Data\CommitteeCollection;
use WiserWebSolutions\Lobbyist\Support\FederalIdentity;
use WiserWebSolutions\Lobbyist\Support\SourceIdentifier;
use WiserWebSolutions\Lobbyist\Support\Xml;

final class SenateCommitteeRoster
{
    public function __construct(private readonly SenateClient $client) {}

    /**
     * @param  list<array<string, mixed>>  $senators
     * @return list<CommitteeAssignment>
     */
    private function senate(string $html, array $senators, CommitteeCollection $committees): array
    {
        if (! str_contains($html, 'Committee Assignments of the '.FederalIdentity::currentCongress().'th Congress')) {
            throw new RuntimeException('The official Senate committee roster is not for the current Congress.');
        }
        $byName = [];
        foreach ($senators as $senator) {
            $byName[$this->nameKey(($senator['last_name'] ?? '').($senator['state'] ?? ''))][] = $senator;
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $byId = $this->index($committees);
        $assignments = [];
        foreach ($this->elements($xpath, '//a[@name]') as $anchor) {
            $people = $byName[$this->nameKey($anchor->getAttribute('name'))] ?? [];
            if (count($people) !== 1) {
                continue;
            }
            $person = $people[0];
            $bioguide = $person['bioguide_id'] ?? null;
            if (! is_string($bioguide) || ! preg_match('/^[A-Z][0-9]{6}$/i', $bioguide)) {
                continue;
            }
            $container = ($this->elements($xpath, 'parent::div/following-sibling::div[1]', $anchor)[0] ?? null);
            if ($container === null) {
                continue;
            }
            foreach ($this->elements($xpath, './ul/li', $container) as $item) {
                $link = ($this->elements($xpath, './strong/a', $item)[0] ?? null);
                if (! $link instanceof DOMElement || ! preg_match('/committee_memberships_([a-z]{4})\.htm/i', $link->getAttribute('href'), $match)) {
                    continue;
                }
                $committee = ($byId[SourceIdentifier::qualify('congress', 'committee', strtolower($match[1]).'00')] ?? null);
                if ($committee === null) {
                    continue;
                }
                $name = trim(($person['first_name'] ?? '').' '.($person['last_name'] ?? ''));
                $headingNode = $this->elements($xpath, './strong', $item)[0] ?? null;
                $heading = $headingNode === null ? '' : $headingNode->textContent;
                $assignments[] = $this->assignment($committee, $bioguide, $name, $this->position($heading), $committees, 'senate.gov');
                foreach ($this->elements($xpath, './ul/li', $item) as $subcommittee) {
                    $title = preg_replace('/\s*\((?:Chairman|Chair|Ranking|Vice Chair)[^)]*\)/i', '', $subcommittee->textContent) ?? '';
                    $matches = $committees->filter(fn (Committee $child): bool => $child->parentId === $committee->id && $this->nameKey($child->name) === $this->nameKey($title));
                    if ($matches->count() === 1) {
                        $assignments[] = $this->assignment($matches->first(), $bioguide, $name, $this->position($subcommittee->textContent), $committees, 'senate.gov');
                    }
                }
            }
        }
        if ($assignments === []) {
            throw new RuntimeException('The official Senate roster contained no recognized committee assignments.');
        }

        return $assignments;
    }

    public function assignments(CommitteeCollection $committees): CommitteeAssignmentCollection
    {
        $senators = Xml::xmlArray($this->client->publicDocument('https://www.senate.gov/general/contact_information/senators_cfm.xml', cached: true));

        return new CommitteeAssignmentCollection($this->senate($this->client->publicDocument('https://www.senate.gov/general/committee_assignments/assignments.htm', cached: true), Xml::items($senators, 'member'), $committees));
    }

    private function assignment(Committee $committee, string $bioguide, string $name, ?string $position, CommitteeCollection $committees, string $source): CommitteeAssignment
    {
        return new CommitteeAssignment(['committee_id' => $committee->id, 'committee' => $committee->name, 'chamber' => $committee->chamber,
            'legislator_id' => FederalIdentity::memberId($bioguide), 'legislator_name' => $name, 'position' => $position,
            'parent_committee_id' => $committee->parentId, 'parent_committee' => $committees->firstWhere('id', $committee->parentId)?->name, 'source' => $source]);
    }

    private function position(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/\(Ranking[^)]*\)/i', $text) => 'Ranking Member',
            (bool) preg_match('/\(Vice Chair[^)]*\)/i', $text) => 'Vice Chair',
            (bool) preg_match('/\(Chair(?:man)?\)/i', $text) => 'Chair',
            default => null,
        };
    }

    private function nameKey(string $name): string
    {
        $name = preg_replace('/\b(subcommittee|committee|on|the|and)\b/i', '', $name) ?? '';

        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $name) ?? '');
    }

    /** @return array<string, Committee> */
    private function index(CommitteeCollection $committees): array
    {
        $index = [];
        foreach ($committees as $committee) {
            $index[(string) $committee->id] = $committee;
        }

        return $index;
    }

    /** @return list<DOMElement> */
    private function elements(DOMXPath $xpath, string $expression, ?DOMNode $context = null): array
    {
        $result = $xpath->query($expression, $context);
        if ($result === false) {
            throw new RuntimeException('Cannot parse the official committee roster.');
        }
        $elements = [];
        foreach ($result as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }
}
