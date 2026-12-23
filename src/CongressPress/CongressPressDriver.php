<?php

namespace WiserWebSolutions\Lobbyist\CongressPress;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use JsonException;
use WiserWebSolutions\Lobbyist\Contracts\Providers\LegislativeMemoProvider;
use WiserWebSolutions\Lobbyist\Data\LegislativeMemo;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Exceptions\SourceUnavailable;
use WiserWebSolutions\Lobbyist\Support\AbstractDriver;
use WiserWebSolutions\Lobbyist\Support\RequestIdentity;

/**
 * Partial public coverage via Derek Willis's Congress Press member archives.
 * https://github.com/dwillis/congress-press
 */
class CongressPressDriver extends AbstractDriver implements LegislativeMemoProvider
{
    protected string $provider = 'congress-press';

    protected ?string $stateContext = 'US';

    public function jurisdictions(): array
    {
        return ['US'];
    }

    /** @return LazyCollection<int, LegislativeMemo> */
    public function legislativeMemos(int|string $sessionId, Chamber $chamber, CarbonInterface $from, CarbonInterface $to): LazyCollection
    {
        $session = (string) $sessionId;
        $start = $from->toDateString();
        $end = $to->toDateString();
        $year = 1789 + ((int) $session - 1) * 2;
        if ($chamber === Chamber::Joint || ! preg_match('/^[1-9]\d{0,2}$/D', $session)
            || $start > $end || $start < $year.'-01-03' || $end >= ($year + 2).'-01-03') {
            throw new InvalidArgumentException('Select a House or Senate publication date range within one Congress.');
        }

        return LazyCollection::make(function () use ($session, $chamber, $start, $end) {
            $seen = [];
            $month = CarbonImmutable::parse($start)->startOfMonth();
            while ($month->toDateString() <= $end) {
                foreach ($this->releases($month) as $record) {
                    $date = $record['date'] ?? null;
                    if (! is_string($date) || $date < $start || $date > $end
                        || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                        || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                        continue;
                    }
                    $memo = DearColleagueLetter::fromRelease($record, $chamber, $session, $this->providerName());
                    if ($memo === null || isset($seen[$memo->id])) {
                        continue;
                    }

                    $seen[$memo->id] = true;
                    yield $memo;
                }
                $month = $month->addMonth();
            }
        });
    }

    /** @return Generator<int, array<string, mixed>> */
    private function releases(CarbonImmutable $month): Generator
    {
        $path = $month->format('Y/Y-m').'.jsonl';
        $response = Http::connectTimeout(10)->timeout(60)->withoutRedirecting()
            ->withHeaders(RequestIdentity::headers('Laravel-Lobbyist-Federal', config('lobbyist-congress-press', [])))
            ->get('https://raw.githubusercontent.com/dwillis/congress-press/main/data/'.$path);
        if (! $response->ok()) {
            throw new SourceUnavailable("Congress Press returned HTTP {$response->status()} for {$path}.");
        }

        $stream = $response->resource();
        $count = 0;
        try {
            while (($line = fgets($stream)) !== false) {
                if (trim($line) === '') {
                    continue;
                }

                $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($record) || ! isset($record['url']) || ! array_key_exists('text', $record)) {
                    throw new SourceUnavailable("Unrecognized Congress Press record in {$path}.");
                }
                $count++;
                yield $record;
            }
            if (! feof($stream) || $count === 0) {
                throw new SourceUnavailable("Missing or incomplete Congress Press archive: {$path}.");
            }
        } catch (JsonException $exception) {
            throw new SourceUnavailable("Invalid Congress Press JSON in {$path}.", previous: $exception);
        } finally {
            fclose($stream);
        }
    }
}
