<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Dto\Procurement\Prepare\Gsfx\GsfxChapter;
use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;

/**
 * Обход главы добавляет позиции перед дочерними главами, а итоги после них.
 * Один экземпляр собирает одну смету.
 *
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 */
final class GsfxChapterRows
{
    /** @var list<AttachedRow> */
    public private(set) array $rows = [];

    /** @var list<array{label: string, kind: string, value: ?string, chapter_number: ?int, source_location: string}> */
    public private(set) array $chapterTotals = [];

    public private(set) int $itemCount = 0;

    public private(set) ?string $laborWorkers = null;

    public private(set) ?string $laborMachinists = null;

    public private(set) string $computedCurrSum = '0.00';

    /** @param array<string, string> $workTypeIndex */
    public function __construct(
        private readonly GsfxDocument $doc,
        private readonly array $workTypeIndex,
        private readonly GsfxPositionMapper $positions,
    ) {
        foreach ($doc->chapters as $idx => $chapter) {
            $this->append($chapter, (string) $idx, false, $idx + 1);
        }
    }

    private function append(GsfxChapter $chapter, string $path, bool $isSubsection, int $chapterOrdinal): void
    {
        $trimmedCaption = trim($chapter->caption);
        $hasMonetarySummary = ($chapter->total !== null && trim($chapter->total) !== '')
            || ($chapter->summary_total !== null && trim($chapter->summary_total) !== '')
            || ($chapter->summary_caption !== null && trim($chapter->summary_caption) !== '');

        // Skip completely empty unnamed `<Chapter />` placeholders (common in GSFX ССРСС).
        if ($trimmedCaption === '' && $chapter->positions === [] && $chapter->chapters === [] && ! $hasMonetarySummary) {
            return;
        }

        $caption = $trimmedCaption !== '' ? $trimmedCaption : 'Раздел';
        $this->rows[] = NativeLayout::makeHeaderRow(
            rowIndex: count($this->rows) + 1,
            rowType: $isSubsection ? RowType::SubsectionHeader : RowType::SectionHeader,
            name: $caption,
            sourceLocation: "gsfx:chapter:{$path}",
        );

        foreach ($chapter->positions as $posIdx => $position) {
            $this->itemCount++;
            [$mapped, $this->laborWorkers, $this->laborMachinists] = $this->positions->map(
                rowIndex: count($this->rows) + 1,
                position: $position,
                doc: $this->doc,
                workTypeIndex: $this->workTypeIndex,
                sourceLocation: "gsfx:chapter:{$path}:pos:{$posIdx}",
                laborWorkers: $this->laborWorkers,
                laborMachinists: $this->laborMachinists,
            );
            if (is_string($mapped['total_price_curr'] ?? null)) {
                $this->computedCurrSum = NativeDecimal::bcAddDecimal($this->computedCurrSum, $mapped['total_price_curr'], NativeDecimal::MONEY_SCALE);
            }
            $this->rows[] = $mapped;
        }

        foreach ($chapter->chapters as $subIdx => $subChapter) {
            $this->append($subChapter, "{$path}.{$subIdx}", true, $chapterOrdinal);
        }

        if ($chapter->total !== null && trim($chapter->total) !== '') {
            $this->chapterTotals[] = [
                'label' => $trimmedCaption !== '' ? 'Итого по главе: '.$trimmedCaption : 'Итого по главе',
                'kind' => TotalKind::DirectCosts->value,
                'value' => NativeDecimal::normalizeScale($chapter->total, NativeDecimal::MONEY_SCALE),
                'chapter_number' => $chapterOrdinal,
                'source_location' => "gsfx:chapter:{$path}:total",
            ];
        }
        if ($chapter->summary_total !== null && trim($chapter->summary_total) !== '') {
            $summaryLabel = $chapter->summary_caption !== null && trim($chapter->summary_caption) !== ''
                ? trim($chapter->summary_caption)
                : 'Нарастающий итог по главам';
            $this->chapterTotals[] = [
                'label' => $summaryLabel,
                'kind' => NativeTax::classifyTotalKind($summaryLabel)->value,
                'value' => NativeDecimal::normalizeScale($chapter->summary_total, NativeDecimal::MONEY_SCALE),
                'chapter_number' => $chapterOrdinal,
                'source_location' => "gsfx:chapter:{$path}:summary",
            ];
        }
    }
}
