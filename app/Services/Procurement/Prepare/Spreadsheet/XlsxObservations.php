<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use XMLReader;

/**
 * Sparse source observations made during the bounded XML pass. Values are
 * literal OOXML strings. A shared string's index points to the resolved text
 * in the grid. Null cache and zero are deliberately different.
 *
 * @phpstan-type Event list<string|null>
 */
final class XlsxObservations
{
    /** @var array<string,list<Event>> */
    private array $sheets = [];

    /** @var array<string,true> */
    private array $limited = [];

    private int $remaining = 524288;

    /** @return list<Event> */
    public function sheet(string $name): array
    {
        return $this->sheets[$name] ?? [];
    }

    public function incomplete(string $name): bool
    {
        return ! isset($this->sheets[$name]) || isset($this->limited[$name]);
    }

    public function inspect(string $name, string $xml): void
    {
        $reader = new XMLReader;
        if ($this->remaining <= 0 || ! @$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return;
        }
        $this->sheets[$name] = [];
        $closed = false;
        $cell = null;
        while (@$reader->read()) {
            $tag = $reader->localName;
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                break;
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT && $tag === 'worksheet') {
                $closed = true;
                break;
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT && $tag === 'c' && $cell !== null) {
                if (! $this->append($name, $cell)) {
                    break;
                }
                $cell = null;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($tag === 'c') {
                $cell = ['cell', $reader->getAttribute('r'), $reader->getAttribute('t') ?? 'n', $reader->getAttribute('s') ?? '0', null, null, null];
                if ($cell[1] === null || ($reader->isEmptyElement && ! $this->append($name, $cell))) {
                    break;
                }
                if ($reader->isEmptyElement) {
                    $cell = null;
                }
            } elseif ($cell !== null && $tag === 'f') {
                $cell[4] = $reader->readString();
                $cell[6] = $reader->getAttribute('si');
            } elseif ($cell !== null && $tag === 'v') {
                $cell[5] = $reader->readString();
            } elseif ($cell !== null && $tag === 't' && $cell[2] === 'inlineStr') {
                $cell[5] = ($cell[5] ?? '').$reader->readString();
            } elseif ($tag === 'mergeCell') {
                if (! $this->append($name, ['merge', $reader->getAttribute('ref')])) {
                    break;
                }
            } elseif (in_array($tag, ['row', 'col'], true) && in_array($reader->getAttribute('hidden'), ['1', 'true'], true)) {
                if (! $this->append($name, $tag === 'row'
                    ? ['hidden_row', $reader->getAttribute('r')]
                    : ['hidden_columns', $reader->getAttribute('min'), $reader->getAttribute('max')])) {
                    break;
                }
            }
        }
        $reader->close();
        if (! $closed) {
            $this->limited[$name] = true;
        }
    }

    /** @param Event $event */
    private function append(string $name, array $event): bool
    {
        $this->remaining -= 36 + strlen(json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if ($this->remaining < 0) {
            return false;
        }
        $this->sheets[$name][] = $event;

        return true;
    }
}
