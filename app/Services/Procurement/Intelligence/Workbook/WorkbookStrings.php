<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Workbook;

use RuntimeException;
use XMLReader;

/** Resolve physical shared-string indices, including runs, without opening relationships. */
final class WorkbookStrings
{
    /**
     * @param  iterable<string>  $parts
     * @return list<string>
     */
    public static function read(iterable $parts): array
    {
        $xml = '';
        foreach ($parts as $part) {
            $xml .= $part;
            if (strlen($xml) > 25165824) {
                throw new RuntimeException('Workbook dictionary limit.');
            }
        }
        $reader = new XMLReader;
        if (str_contains($xml, '<!DOCTYPE') || ! @$reader->XML($xml, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('Invalid shared strings.');
        }
        $strings = [];
        $text = null;
        $run = false;
        try {
            while (@$reader->read()) {
                $name = $reader->localName;
                if ($reader->nodeType === XMLReader::DOC_TYPE || ($reader->depth === 0 && $name !== 'sst' && $reader->nodeType === XMLReader::ELEMENT)) {
                    break;
                }
                if ($reader->depth === 0 && $name === 'sst' && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement)) {
                    return $strings;
                }
                if ($reader->depth === 1 && $name === 'si') {
                    if ($reader->nodeType === XMLReader::ELEMENT) {
                        $text = '';
                        $run = false;
                    }
                    if ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement) {
                        if (! is_string($text) || count($strings) >= 262144) {
                            break;
                        }
                        $strings[] = $text;
                        $text = null;
                    }
                } elseif ($reader->depth === 2 && $name === 'r') {
                    $run = $reader->nodeType === XMLReader::ELEMENT && ! $reader->isEmptyElement;
                } elseif (is_string($text) && $name === 't' && $reader->nodeType === XMLReader::ELEMENT
                    && ($reader->depth === 2 || ($reader->depth === 3 && $run))) {
                    $text .= $reader->readString();
                    if (strlen($text) > 131072) {
                        break;
                    }
                }
            }
        } finally {
            $reader->close();
        }
        throw new RuntimeException('Invalid shared strings.');
    }
}
