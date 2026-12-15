<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisListingFilter;
use App\Dto\Platforms\Eis\EisListingPolicy;
use App\Dto\Procurement\Acquisition\Listing\ListingPlan;
use App\Dto\Procurement\Acquisition\Listing\ListingTask;
use App\Dto\Procurement\Acquisition\Listing\ListingWindow;
use App\Dto\Procurement\Acquisition\Listing\PartitionResult;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Services\Procurement\Platform\Contracts\ListingFilterCodec;
use App\Services\Procurement\Platform\Contracts\ListingPartitioner;

/** Pure plan, never schedules, writes or finalizes children. */
final readonly class EisListingPartitioner implements ListingFilterCodec, ListingPartitioner
{
    public function __construct(private EisListingPolicy $policy = new EisListingPolicy,
        private \DateTimeZone $timezone = new \DateTimeZone('Europe/Moscow'), private int $settleDays = 2)
    {
        if ($settleDays < 0 || $settleDays > 30) {
            throw new \InvalidArgumentException('Invalid EIS settle days.');
        }
    }

    public function restoreFilter(CursorEnvelope $snapshot): EisListingFilter
    {
        if ($snapshot->codecId !== 'eis.filter' || ! in_array($snapshot->schemaVersion, [1, 2, 3], true)) {
            throw new \InvalidArgumentException('Unsupported EIS filter snapshot.');
        }
        $v = json_decode($snapshot->serializedPayload, true, 16, JSON_THROW_ON_ERROR);
        $validCounts = match ($snapshot->schemaVersion) {
            1 => [3],
            2 => [5, 6],
            default => [6],
        };
        if (! is_array($v) || ! in_array(count($v), $validCounts, true) || ! is_array($v['ids'] ?? null) || ! is_array($v['stages'] ?? null)
            || ! array_key_exists('search', $v) || ($v['search'] !== null && ! is_string($v['search']))) {
            throw new \InvalidArgumentException('Invalid EIS filter snapshot.');
        }
        $rawIds = $v['ids'];
        $rawStages = $v['stages'];
        foreach ([$rawIds, $rawStages] as $list) {
            if (! array_is_list($list)) {
                throw new \InvalidArgumentException('Invalid EIS filter list.');
            }
            foreach ($list as $entry) {
                if (! is_string($entry)) {
                    throw new \InvalidArgumentException('Invalid EIS filter value.');
                }
            }
        }

        /** @var list<string> $ids */
        $ids = $rawIds;
        /** @var list<string> $stages */
        $stages = $rawStages;

        if ($snapshot->schemaVersion >= 2 && (! is_bool($v['morphology'] ?? null) || ! is_string($v['sortBy'] ?? null))) {
            throw new \InvalidArgumentException('Invalid EIS filter options.');
        }
        if (array_key_exists('sortAscending', $v) && ! is_bool($v['sortAscending'])) {
            throw new \InvalidArgumentException('Invalid EIS filter sortAscending.');
        }

        $morphology = $snapshot->schemaVersion === 1 ? false : $v['morphology'];
        $sortBy = $snapshot->schemaVersion === 1 ? 'UPDATE_DATE' : $v['sortBy'];
        $sortAscending = $snapshot->schemaVersion === 1 ? true : ($v['sortAscending'] ?? true);

        return new EisListingFilter($ids, $stages, $v['search'], $morphology, $sortBy, $sortAscending);
    }

    public function snapshot(EisListingFilter $filter): CursorEnvelope
    {
        return new CursorEnvelope('eis.filter', 2, json_encode(['ids' => $filter->okpd2Ids,
            'stages' => $filter->stages, 'search' => $filter->search, 'morphology' => $filter->morphology,
            'sortBy' => $filter->sortBy, 'sortAscending' => $filter->sortAscending], JSON_THROW_ON_ERROR));
    }

    /** Pure bounded root allocation; the unallocated tail is explicit, never silently dropped. */
    public function plan(EisListingFilter $filter, string $from, string $through,
        string $dateField = 'publish', string $priceFrom = '0.00', ?string $priceTo = null, int $blockSize = 500): ListingPlan
    {
        $low = $this->cents($priceFrom);
        $high = $priceTo === null ? null : $this->cents($priceTo);
        $cursor = new EisListingCursor($from, $dateField, $low, $high, $filter->fingerprint(), blockSize: $blockSize);
        new EisListingCursor($through, $dateField, $low, $high, $filter->fingerprint(), blockSize: $blockSize);
        if ($from > $through) {
            throw new \InvalidArgumentException('Inverted listing range.');
        }
        $day = new \DateTimeImmutable($from, $this->timezone);
        $windows = [];
        while ($day->format('Y-m-d') <= $through && count($windows) < 400) {
            $cursor = new EisListingCursor($day->format('Y-m-d'), $dateField, $low, $high, $filter->fingerprint(), blockSize: $blockSize);
            $windows[] = new ListingWindow($cursor->envelope(), $cursor->day, $cursor->day,
                $day->modify('+'.($this->settleDays + 1).' days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
            $day = $day->modify('+1 day');
        }
        $tail = null;
        if ($day->format('Y-m-d') <= $through) {
            $cursor = new EisListingCursor($day->format('Y-m-d'), $dateField, $low, $high, $filter->fingerprint(), blockSize: $blockSize);
            $tail = new ListingWindow($cursor->envelope(), $cursor->day, $through,
                (new \DateTimeImmutable($through, $this->timezone))->modify('+'.($this->settleDays + 1).' days')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
        }

        return new ListingPlan($windows, $tail);
    }

    private function cents(string $decimal): int
    {
        if (! preg_match('/^(0|[1-9][0-9]{0,12})(?:\.([0-9]{1,2}))?$/D', $decimal, $m)) {
            throw new \InvalidArgumentException('Invalid decimal partition bound.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /** Scope identity deliberately excludes the requested date horizon, but includes its axis and declared price scope. */
    public function streamKey(int $registryId, CursorEnvelope $cursor, ContentHash $accessPolicy,
        string $adapterVersion): ContentHash
    {
        if ($registryId < 1 || $adapterVersion === '') {
            throw new \InvalidArgumentException('Invalid listing stream identity.');
        }
        $p = EisListingCursor::decode($cursor);

        return ContentHash::of(json_encode([$registryId, $p->filterHash->hex,
            $accessPolicy->hex, $adapterVersion, $p->dateField, $p->lowCents, $p->highCents, $p->blockSize], JSON_THROW_ON_ERROR));
    }

    /** Pure closing/outage recovery from the immutable assignment, independent of the current profile. */
    public function recoveryPlan(ListingTask $task): ListingPlan
    {
        $p = EisListingCursor::decode($task->rootCursor);

        return $this->plan(filter: $this->restoreFilter($task->filter), from: $task->windowStart, through: $task->windowEnd, dateField: $p->dateField,
            priceFrom: EisListingCursor::decimal($p->lowCents), priceTo: $p->highCents === null ? null : EisListingCursor::decimal($p->highCents), blockSize: $p->blockSize);
    }

    public function split(CursorEnvelope $cursor, int $allocatedPartitions): PartitionResult
    {
        $partition = EisListingCursor::decode($cursor);
        if ($allocatedPartitions < 1) {
            throw new \InvalidArgumentException('Invalid allocated partition count.');
        }
        $low = $partition->lowCents;
        $high = $partition->highCents;
        $width = ($high ?? EisListingCursor::MAX_PRICE_CENTS) - $low;
        if ($width <= $this->policy->minIntervalCents || $partition->depth >= $this->policy->maxDepth || $allocatedPartitions + 2 > $this->policy->maxPartitions) {
            return new PartitionResult([], AssessmentReason::Overflow);
        }
        if ($high === null) {
            // Logarithmic (geometric-mean) pivot avoids starting near 1 RUB and overflowing maxDepth.
            $anchor = max($low, $this->policy->minIntervalCents);
            $geoMid = (int) round(sqrt((float) $anchor * (float) EisListingCursor::MAX_PRICE_CENTS));
            $mid = min(EisListingCursor::MAX_PRICE_CENTS - 1, max($low + $this->policy->minIntervalCents, $geoMid));
        } else {
            $mid = $low + intdiv($width, 2);
        }

        return new PartitionResult(array_map(static fn (array $range): CursorEnvelope => (new EisListingCursor(
            day: $partition->day, dateField: $partition->dateField, lowCents: $range[0], highCents: $range[1],
            filterHash: $partition->filterHash, depth: $partition->depth + 1, blockSize: $partition->blockSize,
        ))->envelope(), [[$low, $mid], [$mid + 1, $high]]));
    }
}
