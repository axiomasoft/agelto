<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use InvalidArgumentException;

/**
 * Проиндексированный фрагмент подготовленного представления (S02: SourcePart).
 *
 * ID локален в представлении. Повторяющиеся заголовки таблиц на разрыве страниц
 * маркируются как `isContextOnly = true` и не участвуют как дополнительный объём.
 */
final readonly class FragmentPart
{
    public function __construct(
        public string $id,
        public int $documentVersionId,
        public int $representationId,
        public string $representationHash,
        public FragmentPartKind $kind,
        public FragmentNavigationType $navigationType,
        public ?int $originalPage,
        public int $blockIndex,
        public int $charStart,
        public int $charEnd,
        public string $text,
        public bool $isContextOnly = false,
        public bool $checked = true,
        public ?string $repeatsFragmentId = null,
        public ?string $sourceAddress = null,
    ) {
        if ($this->id === '') {
            throw new InvalidArgumentException('Fragment ID must not be empty.');
        }

        if ($this->navigationType === FragmentNavigationType::VerifiedOriginalPage && ($this->originalPage === null || $this->originalPage < 1)) {
            throw new InvalidArgumentException('Verified original page navigation requires a positive originalPage.');
        }

        if ($this->navigationType === FragmentNavigationType::RepresentationBlock && $this->originalPage !== null) {
            throw new InvalidArgumentException('Representation block navigation must not fabricate originalPage.');
        }

        if ($this->blockIndex < 1) {
            throw new InvalidArgumentException('Block index must be >= 1.');
        }

        if ($this->charStart < 0 || $this->charEnd < $this->charStart) {
            throw new InvalidArgumentException('Fragment character range is invalid.');
        }
    }

    /**
     * Структурированный локатор фрагмента.
     *
     * Для `representation_block` ключ `page` никогда не добавляется.
     *
     * @return array<string, int|string>
     */
    public function locator(?string $quote = null): array
    {
        $base = [
            'fragment_id' => $this->id,
            'document_version_id' => $this->documentVersionId,
            'representation_id' => $this->representationId,
            'navigation_type' => $this->navigationType->value,
            'block_index' => $this->blockIndex,
            'char_start' => $this->charStart,
            'char_end' => $this->charEnd,
        ];

        if ($this->navigationType === FragmentNavigationType::VerifiedOriginalPage && $this->originalPage !== null) {
            $base['page'] = $this->originalPage;
        }

        if ($this->sourceAddress !== null) {
            $base['source_address'] = $this->quotedAddress($this->sourceAddress, $quote);
        }

        return $base;
    }

    /** Сужаем строку только по однозначной цитате целых ячеек без пропусков столбцов. */
    private function quotedAddress(string $address, ?string $quote): string
    {
        if ($quote === null || $quote === '' || ! preg_match('/^(sheet:\d+!)A(\d+):([A-Z]+)\2$/D', $address, $matches)) {
            return $address;
        }
        $width = substr_count($this->text, "\t") + 1;
        $line = "\t".$this->text."\t";
        $needle = "\t".$quote."\t";
        $position = strpos($line, $needle);
        if ($position === false || $position !== strrpos($line, $needle) || RegionPlanner::column($width) !== $matches[3]) {
            return $address;
        }
        $start = substr_count(substr($line, 0, $position), "\t") + 1;
        $end = $start + substr_count($quote, "\t");

        return $matches[1].RegionPlanner::column($start).$matches[2].':'.RegionPlanner::column($end).$matches[2];
    }
}
