<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use XMLReader;

/** Independent ordered XML evidence. Addresses use one-based sibling ordinals per qualified tag. */
final class XmlInventory
{
    /**
     * Element [parent, ordinal, tag, attributes] or text [parent, value].
     * Parent is an offset in the event stream, -1 for the document.
     *
     * @return array{events:list<array<mixed>>,gap:?string,redacted:bool}
     */
    public static function read(string $file): array
    {
        $reader = new XMLReader;
        $invalid = ['events' => [], 'gap' => 'xml_unavailable', 'redacted' => false];
        if (str_contains($file, '://') || ! is_file($file) || filesize($file) > 16777216
            || ! @$reader->open($file, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return $invalid;
        }
        $remaining = 524288;
        $events = [];
        $parents = [-1 => -1];
        $counts = [];
        $gap = 'xml_unavailable';
        $errors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            while ($reader->read()) {
                $depth = $reader->depth;
                if ($depth > 64 || count($events) >= 16384) {
                    $gap = 'xml_inventory_limit';
                    break;
                }
                $parent = $parents[$depth - 1] ?? -1;
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $tag = $reader->name;
                    $ordinal = ($counts[$depth][$tag] ?? 0) + 1;
                    $counts[$depth][$tag] = $ordinal;
                    $counts[$depth + 1] = [];
                    $parents[$depth] = count($events);
                    $attributes = [];
                    if ($reader->moveToFirstAttribute()) {
                        do {
                            if (count($attributes) >= 256 || strlen($reader->value) > 8192) {
                                $gap = 'xml_inventory_limit';
                                break 2;
                            }
                            $attributes[] = [$reader->name, $reader->value];
                        } while ($reader->moveToNextAttribute());
                        $reader->moveToElement();
                    }
                    $event = [$parent, $ordinal, $tag, $attributes];
                    if ($depth === 0 && $reader->isEmptyElement) {
                        $gap = null;
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($depth === 0) {
                        $gap = null;
                    }

                    continue;
                } elseif (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                    $event = [$parent, $reader->value];
                } elseif (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY_REF], true)) {
                    return $invalid;
                } else {
                    continue;
                }
                $remaining -= 24 + strlen(json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                if ($remaining < 0) {
                    $gap = 'xml_inventory_limit';
                    break;
                }
                $events[] = $event;
            }
            if (libxml_get_last_error() !== false) {
                return $invalid;
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
        $safe = (new PiiRedactor)->redactPayload($events);

        /** @var list<array<mixed>> $clean */
        $clean = $safe->payload;

        return ['events' => $clean, 'gap' => $gap, 'redacted' => $safe->piiState === PiiState::Redacted];
    }
}
