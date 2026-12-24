<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Listing;

use App\Dto\Platforms\Eis\EisRssParseResult;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummaries;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummary;
use App\Dto\Procurement\Acquisition\Listing\ListingFacts;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Services\Platforms\Eis\Card\CardDomHelper;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Platforms\Eis\EisXmlLoader;

/**
 * Разбор RSS-ленты расширенного поиска ЕИС (`/epz/order/extendedsearch/rss`)
 * в канонический набор {@see ProcurementSummaries}.
 *
 * Используется как переключаемый альтернативный источник листинга (`listing_source_mode = rss`).
 */
final readonly class EisRssListingParser
{
    public function parse(string $xml): ?ProcurementSummaries
    {
        $result = $this->parseDetailed($xml);

        return $result instanceof EisRssParseResult ? $result->summaries : null;
    }

    /**
     * Обрезанная или не-XML лента — сбой источника; корректный XML без `/rss/channel` — изменение схемы.
     */
    public function parseDetailed(string $xml): EisRssParseResult|EisXmlParseFailure
    {
        $doc = EisXmlLoader::load($xml);
        if ($doc instanceof EisXmlParseFailure) {
            return $doc;
        }

        $xpath = new \DOMXPath($doc);
        $channelNodes = $xpath->query('/rss/channel');
        $items = $xpath->query('/rss/channel/item');
        if ($channelNodes === false || $channelNodes->length === 0 || $items === false) {
            return EisXmlParseFailure::UnexpectedSchema;
        }

        $summaries = [];
        $seenFingerprints = [];
        $rawCount = 0;
        $duplicateCount = 0;
        $conflictingDuplicateCount = 0;
        $rejectedCount = 0;
        $rejectionReasons = [];

        $recordRejection = static function (string $reason) use (&$rejectedCount, &$rejectionReasons): void {
            $rejectedCount++;
            $rejectionReasons[$reason] = ($rejectionReasons[$reason] ?? 0) + 1;
        };

        foreach ($items as $item) {
            if (! $item instanceof \DOMNode) {
                continue;
            }
            $rawCount++;
            $link = $this->childText($xpath, 'link', $item) ?? '';
            $rawTitle = $this->childText($xpath, 'title', $item) ?? '';
            $description = $this->childText($xpath, 'description', $item) ?? '';
            $pubDateRaw = $this->childText($xpath, 'pubDate', $item) ?? '';

            $regNumber = $this->extractRegNumber($link, $rawTitle, $description);
            if ($regNumber === null) {
                $recordRejection('missing_reg_number');

                continue;
            }

            $plainDesc = html_entity_decode(strip_tags(str_replace(['<br/>', '<br>', '<br />'], "\n", $description)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            $objectTitle = $this->extractField($plainDesc, 'Наименование объекта закупки')
                ?? trim(preg_replace('/^№\s*\d+\s*/u', '', $rawTitle) ?? $rawTitle);
            $stage = $this->extractField($plainDesc, 'Этап размещения') ?? '';
            $customerName = $this->extractField($plainDesc, 'Наименование Заказчика')
                ?? $this->extractField($plainDesc, 'Заказчик');
            $priceRaw = $this->extractField($plainDesc, 'Начальная цена контракта')
                ?? $this->extractField($plainDesc, 'Начальная (максимальная) цена контракта');
            $initialPrice = $priceRaw !== null ? CardDomHelper::normalizeMoney($priceRaw) : null;

            $publishedAt = $this->parseDate($pubDateRaw)
                ?? $this->parseDate($this->extractField($plainDesc, 'Размещено') ?? '');
            $updatedAt = $this->parseDate($this->extractField($plainDesc, 'Обновлено') ?? '') ?? $publishedAt;
            $publishedAt ??= $updatedAt;

            if ($publishedAt === null || $updatedAt === null) {
                if (isset($seenFingerprints[$regNumber])) {
                    $conflictingDuplicateCount++;
                    $recordRejection('conflicting_duplicate');
                } else {
                    $recordRejection('missing_date');
                }

                continue;
            }

            $fingerprint = ContentHash::of(json_encode([
                'regNumber' => $regNumber,
                'title' => $objectTitle,
                'stage' => $stage,
                'price' => $initialPrice,
                'published' => $publishedAt->format(\DateTimeInterface::ATOM),
                'updated' => $updatedAt->format(\DateTimeInterface::ATOM),
            ], JSON_THROW_ON_ERROR));

            if (isset($seenFingerprints[$regNumber])) {
                if ($seenFingerprints[$regNumber] === $fingerprint->hex) {
                    $duplicateCount++;
                } else {
                    $conflictingDuplicateCount++;
                    $recordRejection('conflicting_duplicate');
                }

                continue;
            }
            $seenFingerprints[$regNumber] = $fingerprint->hex;

            $procedure = $this->extractProcedureFromLink($link);
            $locator = $procedure !== null ? new CursorEnvelope('eis.card', 1, $procedure) : null;

            $summaries[] = new ProcurementSummary(
                identity: new SourceIdentity(
                    new PlatformCode(EisDefinition::CODE),
                    new SourceIdentifierType(EisDefinition::REGISTRY_44),
                    new SourceIdentifierValue($regNumber),
                ),
                title: $objectTitle,
                sourceStage: $stage,
                publishedAt: $publishedAt,
                updatedAt: $updatedAt,
                fingerprint: $fingerprint,
                initialPrice: $initialPrice,
                currency: 'RUB',
                detailLocator: $locator,
                updatedAtDayPrecision: false,
                facts: $customerName !== null ? new ListingFacts(customerName: $customerName) : null,
            );
        }

        return new EisRssParseResult(
            summaries: new ProcurementSummaries($summaries),
            rawCount: $rawCount,
            acceptedCount: count($summaries),
            duplicateCount: $duplicateCount,
            conflictingDuplicateCount: $conflictingDuplicateCount,
            rejectedCount: $rejectedCount,
            rejectionReasons: $rejectionReasons,
        );
    }

    private function childText(\DOMXPath $xpath, string $tag, \DOMNode $context): ?string
    {
        $nodes = $xpath->query('./*[local-name()="'.$tag.'"]', $context);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        $first = $nodes->item(0);
        if (! $first instanceof \DOMNode) {
            return null;
        }
        $value = trim((string) $first->textContent);

        return $value === '' ? null : $value;
    }

    private function extractRegNumber(string $link, string $title, string $description): ?string
    {
        if (preg_match('/[?&]regNumber=(\d{19})\b/', $link, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/\b(\d{19})\b/', $title, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/(?:№|N|№\s*извещения|закупк[а-яё\s]*№)\s*(\d{19})\b/ui', $description, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function extractField(string $plainText, string $label): ?string
    {
        $quoted = preg_quote($label, '/');
        if (preg_match('/'.$quoted.'\s*:\s*([^\r\n]+)/ui', $plainText, $m) === 1) {
            $value = trim($m[1] ?? '');

            return $value === '' ? null : $value;
        }

        return null;
    }

    private function extractProcedureFromLink(string $link): ?string
    {
        if (preg_match('#/epz/order/notice/([a-z0-9]+)/view/#i', $link, $m) === 1) {
            return strtolower($m[1]);
        }

        return null;
    }

    private function parseDate(string $raw): ?\DateTimeImmutable
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $tz = new \DateTimeZone('Europe/Moscow');
        foreach ([\DateTimeInterface::RSS, \DateTimeInterface::RFC2822, \DateTimeInterface::ATOM, '!d.m.Y H:i:s', '!d.m.Y H:i', '!d.m.Y', '!Y-m-d\TH:i:sP', '!Y-m-d H:i:s'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, $trimmed, $tz);
            $errors = \DateTimeImmutable::getLastErrors();
            $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
            if ($dt instanceof \DateTimeImmutable && ! $hasErrors) {
                return $dt->setTimezone(new \DateTimeZone('UTC'));
            }
        }

        return null;
    }
}
