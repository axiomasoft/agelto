<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Planning;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;

/** Independently prepared original pages and anchors. No model result or raw text. */
final readonly class PageSourceManifest
{
    /** @var array<int,int> */
    private array $lastLines;

    public ?string $positionHash;

    public const int GRID_WINDOW_LINES = 120;

    public const int LOGICAL_PAGE_LINES = 500;

    /**
     * @param  array<string,int>  $anchors
     * @param  list<int>  $blankPages
     */
    public function __construct(public ContentHash $representationHash, public int $pageCount,
        public array $anchors, public array $blankPages, public ?PositionManifest $positions = null, public int $logicalPageLines = self::LOGICAL_PAGE_LINES)
    {
        if ($positions !== null && ($positions->representationHash !== $representationHash->hex || ! in_array($logicalPageLines, [self::GRID_WINDOW_LINES, self::LOGICAL_PAGE_LINES], true))) {
            throw new \InvalidArgumentException('Position manifest source mismatch.');
        }
        if ($pageCount < 1 || $pageCount > 4096 || count($anchors) > 65536
            || count(array_unique($blankPages)) !== count($blankPages)) {
            throw new \InvalidArgumentException('Invalid bounded source page manifest.');
        }
        if ($positions !== null && $positions->confidence !== 'unknown') {
            $previous = -1;
            foreach ($positions->entries as $id => $entry) {
                [$start, $end] = $positions->span($id);
                if ($start <= $previous || $end < $start || $end >= $pageCount * 100000
                    || ! isset($anchors[PositionManifest::anchor($start)])) {
                    throw new \InvalidArgumentException('Ambiguous position coordinates.');
                }
                $previous = $end;
            }
        }
        // Индекс строится один раз на источник. Не сканируем пустой хвост
        // координат до 100000 и не хешируем всю книгу для каждого окна.
        $this->positionHash = $positions === null ? null : CanonicalJson::hash($positions->fields());
        $lastLines = [];
        foreach ($anchors as $anchor => $page) {
            if (preg_match('/line:(\d+)$/D', $anchor, $match)) {
                $lastLines[$page] = max((int) $match[1], $lastLines[$page] ?? 0);
            }
            if ($page < 0 || $page >= $pageCount
                || preg_match('/^page:'.$page.'(?::line:[0-9]+)?$/D', $anchor) !== 1) {
                throw new \InvalidArgumentException('Source anchor escapes original pages.');
            }
        }
        $this->lastLines = $lastLines;
        for ($page = 0; $page < $pageCount; $page++) {
            if (($anchors['page:'.$page] ?? null) !== $page) {
                throw new \InvalidArgumentException('Source manifest omits an original page.');
            }
        }
        foreach ($blankPages as $page) {
            if ($page < 0 || $page >= $pageCount) {
                throw new \InvalidArgumentException('Blank proof escapes source.');
            }
        }
    }

    /** @return array<string,mixed> */
    public function fields(): array
    {
        return ['version' => 1, 'representation_hash' => $this->representationHash->hex, 'page_count' => $this->pageCount,
            'anchors' => (object) $this->anchors, 'blank_pages' => $this->blankPages,
            ...($this->positions === null ? [] : ['position_manifest' => $this->positions->fields(), 'position_manifest_sha256' => $this->positionHash, 'logical_page_lines' => $this->logicalPageLines])];
    }

    public static function restore(string $json): self
    {
        $r = PayloadReader::json($json);
        $positions = null;
        $lines = self::LOGICAL_PAGE_LINES;
        if (property_exists($r->object, 'position_manifest')) {
            $lines = $r->integer('logical_page_lines');
            $positions = PositionManifest::fromMeta(CanonicalJson::decodeAssocObject($json), $r->string('representation_hash'))
                ?? throw new \InvalidArgumentException('Invalid sealed position manifest.');
        }
        if ($r->integer('version') !== 1) {
            throw new \InvalidArgumentException('Unknown source page codec.');
        }
        $anchors = [];
        foreach (get_object_vars($r->object('anchors')->object) as $key => $value) {
            if (! is_string($key) || ! is_int($value)) {
                throw new \InvalidArgumentException('Invalid source anchor codec.');
            }
            $anchors[$key] = $value;
        }
        $blank = [];
        foreach ($r->list('blank_pages') as $page) {
            if (! is_int($page)) {
                throw new \InvalidArgumentException('Invalid blank-page proof.');
            }
            $blank[] = $page;
        }
        $manifest = new self(new ContentHash($r->string('representation_hash')), $r->integer('page_count'), $anchors, $blank, $positions, $lines);
        if (CanonicalJson::encode($manifest->fields()) !== CanonicalJson::encode($r->object)) {
            throw new \InvalidArgumentException('Source manifest codec drift.');
        }

        return $manifest;
    }

    /** Строки TextGrid без надёжных ID задают объём чтения, а не число позиций. */
    public function gridRange(PageRange $pages): RowRange
    {
        if ($this->logicalPageLines !== self::GRID_WINDOW_LINES || $pages->end > $this->pageCount) {
            throw new \InvalidArgumentException('Grid pages outside source.');
        }
        $last = $pages->end - 1;
        $end = $pages->end === $this->pageCount
            ? $last * self::GRID_WINDOW_LINES + ($this->lastLines[$last] ?? 0) + 1
            : $pages->end * self::GRID_WINDOW_LINES;

        return new RowRange($pages->start * self::GRID_WINDOW_LINES, $end);
    }

    /** @return array<string,int> */
    public function gridAnchors(RowRange $range): array
    {
        if ($range->end > $this->gridRange(new PageRange(0, $this->pageCount))->end) {
            throw new \InvalidArgumentException('Grid lines outside source.');
        }
        $anchors = [];
        for ($i = $range->start; $i < $range->end; $i++) {
            $page = intdiv($i, self::GRID_WINDOW_LINES);
            $anchors['page:'.$page] = $page;
            $key = PositionManifest::anchor($page * 100000 + $i % self::GRID_WINDOW_LINES);
            if (isset($this->anchors[$key])) {
                $anchors[$key] = $page;
            }
        }

        return $anchors;
    }

    /** @return non-empty-array<string,int> */
    public function positionAnchors(PositionRange $range): array
    {
        $manifest = $this->positions ?? throw new \InvalidArgumentException('Missing position source.');
        $first = $manifest->span($range->start)[0];
        $last = $manifest->span($range->end - 1)[1];
        // Промежутки с подытогами принадлежат предыдущей позиции. Соседние
        // позиции не попадают в запрос даже при доборе на той же странице.
        $next = $range->end < count($manifest->entries) ? $manifest->span($range->end)[0] : $this->pageCount * 100000;
        // Если концевик вынесен на отдельную страницу без позиций, последняя
        // позиция владеет им до границы следующего контейнера.
        $lastPage = max(intdiv($last, 100000), intdiv($next, 100000) - 1);
        $anchors = [];
        for ($page = intdiv($first, 100000); $page <= $lastPage; $page++) {
            $anchors['page:'.$page] = $page;
            $end = min($next, $page * 100000 + ($this->lastLines[$page] ?? -1) + 1);
            for ($i = max($first, $page * 100000); $i < $end; $i++) {
                $anchor = PositionManifest::anchor($i);
                if (isset($this->anchors[$anchor])) {
                    $anchors[$anchor] = $page;
                }
            }
        }
        for ($i = $range->start; $i < $range->end; $i++) {
            if (! isset($anchors[PositionManifest::anchor($manifest->span($i)[0])])) {
                throw new \InvalidArgumentException('Position outside prepared source.');
            }
        }

        if ($anchors === []) {
            throw new \InvalidArgumentException('Empty position window.');
        }

        return $anchors;
    }

    /** @return array<string,int> */
    public function anchorsFor(PageRange $range): array
    {
        if ($range->end > $this->pageCount) {
            throw new \InvalidArgumentException('Page range escapes source.');
        }

        return array_filter($this->anchors, static fn (int $page): bool => $page >= $range->start && $page < $range->end);
    }
}
