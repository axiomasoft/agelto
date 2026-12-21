<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Specification;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalTag;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedClaim;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedTechSpecProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPartKind;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Детерминированный выделитель секции `specification` (`section_role_id = 2`, `specification/1`)
 * внутри контейнера `document-extraction/1` технического задания (`tech_spec`, 05.2a, S05).
 *
 * Формирует секцию спецификации только при наличии явного раздела/таблицы спецификации
 * или тега `document_kind=specification`, сохраняя:
 * - путь заголовков (`heading_path`), номер строки (`row_ref`), узел (`node_ref`), состав комплекта (`parent_item_ref`/`kit_composition`);
 * - марку как написана (`brand_as_written`) и примечание об альтернативах (`alternatives_allowed`/`alternatives_note`);
 * - связанные параметры (`numeric_range`) и только применимые сноски того же листа/блока (сноски с другого листа без связи игнорируются);
 * - строгие доказательные ссылки (`fragment_span` и `evidence[].locator`) и детерминированный `span_hash` для идемпотентности.
 */
final readonly class SpecificationSectionExtractor
{
    public function __construct(
        private PiiRedactor $piiRedactor = new PiiRedactor,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function extract(
        ValidatedTechSpecProposal $validated,
        TechSpecReview $review,
        FragmentManifest $manifest,
        string $promptVersion,
    ): ?array {
        $quantityClaims = array_values(array_filter(
            $review->activeClaims,
            static fn (ValidatedClaim $claim): bool => $claim->valueKind === 'quantity',
        ));
        if ($quantityClaims === []) {
            return null;
        }

        $hasSpecTag = $this->hasSpecificationDocumentKindTag($validated->tags);
        $specHeadingParts = $this->findSpecificationHeadingParts($manifest);
        $tableRowIds = $this->collectTableRowFragmentIds($manifest);

        if (! $hasSpecTag && $specHeadingParts === [] && $tableRowIds === []) {
            return null;
        }

        $specScopeFragmentIds = $this->resolveSpecificationScopeFragmentIds(
            manifest: $manifest,
            hasSpecTag: $hasSpecTag,
            specHeadingParts: $specHeadingParts,
            tableRowIds: $tableRowIds,
        );

        $scopedQuantityClaims = array_values(array_filter(
            $quantityClaims,
            static function (ValidatedClaim $claim) use ($specScopeFragmentIds, $hasSpecTag): bool {
                if ($hasSpecTag) {
                    return true;
                }
                foreach ($claim->evidence as $ev) {
                    if (isset($specScopeFragmentIds[$ev['fragment_id']])) {
                        return true;
                    }
                }

                return false;
            },
        ));

        if ($scopedQuantityClaims === []) {
            return null;
        }

        usort($scopedQuantityClaims, static fn (ValidatedClaim $a, ValidatedClaim $b): int => strcmp($a->id, $b->id));

        /** @var array<string, list<ValidatedClaim>> $rangesByItem */
        $rangesByItem = [];
        foreach ($review->activeClaims as $claim) {
            if ($claim->valueKind === 'numeric_range') {
                $rangesByItem[$claim->item][] = $claim;
            }
        }

        /** @var array<string, list<string>> $childrenByParentItem */
        $childrenByParentItem = [];
        foreach ($scopedQuantityClaims as $claim) {
            if ($claim->parentItem !== null) {
                $childrenByParentItem[$claim->parentItem][] = $claim->item;
            }
        }

        /** @var array<string, list<ProposalTag>> $tagsByClaimId */
        $tagsByClaimId = [];
        foreach ($validated->tags as $tag) {
            foreach ($tag->claimIds as $claimId) {
                $tagsByClaimId[$claimId][] = $tag;
            }
        }

        /** @var array<string, int> $partOrder */
        $partOrder = [];
        foreach ($manifest->parts as $idx => $part) {
            $partOrder[$part->id] = $idx;
        }

        $items = [];
        /** @var array<string, true> $usedFragmentIds */
        $usedFragmentIds = [];
        $sectionHeadingPath = $this->resolveSectionHeadingPath($specHeadingParts);

        foreach ($scopedQuantityClaims as $claim) {
            $itemParts = [];
            $evidencePayload = [];

            foreach ($claim->evidence as $ev) {
                $fragId = $ev['fragment_id'];
                $usedFragmentIds[$fragId] = true;
                $part = $manifest->part($fragId);
                if ($part !== null) {
                    $itemParts[] = $part;
                }

                $locator = $this->normalizeLocator($ev['locator'], $manifest, $part);
                $evidencePayload[] = [
                    'fragment_id' => $fragId,
                    'quote' => $ev['quote'],
                    'locator' => $locator,
                ];
            }

            $headingPath = $this->resolveItemHeadingPath($manifest, $itemParts, $sectionHeadingPath);
            $applicableFootnotes = $this->resolveApplicableFootnotes($manifest, $claim, $itemParts);
            $brandAsWritten = $this->resolveBrandAsWritten($claim, $tagsByClaimId[$claim->id] ?? [], $itemParts);
            [$alternativesAllowed, $alternativesNote] = $this->resolveAlternatives(
                claim: $claim,
                tags: $tagsByClaimId[$claim->id] ?? [],
                itemParts: $itemParts,
                applicableFootnotes: $applicableFootnotes,
            );
            $rowRef = $this->resolveRowRef($itemParts);
            $nodeRef = $this->resolveNodeRef($headingPath, $itemParts, $claim);

            $parameters = [];
            foreach ($rangesByItem[$claim->item] ?? [] as $range) {
                $parameters[] = [
                    'parameter' => $range->parameter ?? 'parameter',
                    'operator' => $range->operator ?? 'eq',
                    'value' => $range->valueRaw,
                    'value_max' => $range->valueMaxRaw,
                    'unit_raw' => $range->unitRaw,
                    'canonical_unit_code' => $range->canonicalUnitCode(),
                    'value_si' => $range->valueSi(),
                    'value_max_si' => $range->valueMaxSi(),
                ];
            }

            $kitComposition = array_values(array_unique($childrenByParentItem[$claim->item] ?? []));
            sort($kitComposition);

            $items[] = [
                'id' => $claim->id,
                'item_ref' => $claim->item,
                'parent_item_ref' => $claim->parentItem,
                'row_ref' => $rowRef,
                'heading_path' => $headingPath,
                'node_ref' => $nodeRef,
                'name' => $claim->name ?? $claim->item,
                'brand_as_written' => $brandAsWritten,
                'alternatives_allowed' => $alternativesAllowed,
                'alternatives_note' => $alternativesNote,
                'kit_composition' => $kitComposition,
                'quantity' => $claim->valueRaw,
                'unit_raw' => $claim->unitRaw,
                'canonical_unit_code' => $claim->canonicalUnitCode(),
                'unit_id' => $claim->unitId(),
                'dimension' => $claim->dimension(),
                'base_si_unit' => $claim->normalizedValue->baseSiUnit,
                'value_si' => $claim->valueSi(),
                'role' => $claim->role ?? 'uncertain',
                'actor' => $claim->actor ?? 'unknown',
                'provenance_tier' => $claim->provenanceTier,
                'null_reason' => $claim->nullReason,
                'parameters' => $parameters,
                'applicable_footnotes' => $applicableFootnotes,
                'evidence' => $evidencePayload,
            ];
        }

        $fragmentIds = array_keys($usedFragmentIds);
        usort($fragmentIds, static fn (string $a, string $b): int => ($partOrder[$a] ?? PHP_INT_MAX) <=> ($partOrder[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        if ($fragmentIds === []) {
            return null;
        }

        $fragmentSpan = [
            'representation_id' => $manifest->representationId,
            'fragment_ids' => $fragmentIds,
            'fragment_count' => count($fragmentIds),
            'first_fragment_id' => $fragmentIds[0],
            'last_fragment_id' => $fragmentIds[count($fragmentIds) - 1],
        ];
        if ($sectionHeadingPath !== []) {
            $fragmentSpan['heading_path'] = $sectionHeadingPath;
        }

        $payload = [
            'schema' => DocumentExtractionSchemaValidator::SPECIFICATION_SECTION_SCHEMA,
            'items' => $items,
        ];
        if ($sectionHeadingPath !== []) {
            $payload['heading_path'] = $sectionHeadingPath;
        }

        $spanHash = ContentHash::of(CanonicalJson::encode($fragmentSpan))->hex;

        return [
            'role' => SectionRoleCode::Specification->key(),
            'fragment_span' => $fragmentSpan,
            'schema' => DocumentExtractionSchemaValidator::SPECIFICATION_SECTION_SCHEMA,
            'status' => SectionStatusCode::Accepted->key(),
            'null_reason' => null,
            'payload' => $payload,
            'prompt_version' => $promptVersion,
            'span_hash' => $spanHash,
            'claims_count' => count($items),
            'issues_count' => 0,
        ];
    }

    /**
     * @param  list<ProposalTag>  $tags
     */
    private function hasSpecificationDocumentKindTag(array $tags): bool
    {
        foreach ($tags as $tag) {
            if ($tag->axis !== 'document_kind') {
                continue;
            }
            $lower = mb_strtolower(trim($tag->label), 'UTF-8');
            if ($lower === 'specification'
                || str_contains($lower, 'спецификац')
                || str_contains($lower, 'ведомость оборудован')
                || str_contains($lower, 'перечень поставляем')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<FragmentPart>
     */
    private function findSpecificationHeadingParts(FragmentManifest $manifest): array
    {
        $found = [];
        foreach ($manifest->parts as $part) {
            if ($part->isContextOnly) {
                continue;
            }
            $firstLine = trim(explode("\n", $part->text)[0]);
            if (preg_match('/^(?:(?:раздел|приложение|таблица|п\.)\s*[0-9а-яa-z.]*\s*[-—:.]?\s*)?(?:техническая\s+)?(?:спецификация|ведомость\s+(?:оборудования|материалов|поставки)|перечень\s+поставляемого\s+оборудования)\b/iu', $firstLine) === 1) {
                $found[] = $part;
            }
        }

        return $found;
    }

    /**
     * @return array<string, true>
     */
    private function collectTableRowFragmentIds(FragmentManifest $manifest): array
    {
        $ids = [];
        foreach ($manifest->tableRows() as $row) {
            $ids[$row->id] = true;
        }

        return $ids;
    }

    /**
     * @param  list<FragmentPart>  $specHeadingParts
     * @param  array<string, true>  $tableRowIds
     * @return array<string, true>
     */
    private function resolveSpecificationScopeFragmentIds(
        FragmentManifest $manifest,
        bool $hasSpecTag,
        array $specHeadingParts,
        array $tableRowIds,
    ): array {
        if ($hasSpecTag) {
            $all = [];
            foreach ($manifest->nonContextParts() as $part) {
                $all[$part->id] = true;
            }

            return $all;
        }

        $scoped = $tableRowIds;

        if ($specHeadingParts !== []) {
            $specBlocks = [];
            $firstSpecIndex = null;
            foreach ($manifest->parts as $index => $part) {
                foreach ($specHeadingParts as $heading) {
                    if ($heading->id === $part->id) {
                        $specBlocks[$part->blockIndex] = true;
                        $firstSpecIndex = $firstSpecIndex === null ? $index : min($firstSpecIndex, $index);
                    }
                }
            }

            if ($firstSpecIndex !== null) {
                for ($i = $firstSpecIndex, $count = count($manifest->parts); $i < $count; $i++) {
                    $part = $manifest->parts[$i];
                    if ($part->isContextOnly) {
                        continue;
                    }
                    if ($i > $firstSpecIndex && ! isset($specBlocks[$part->blockIndex]) && $this->looksLikeUnrelatedMajorSectionHeading($part)) {
                        break;
                    }
                    $scoped[$part->id] = true;
                }
            }
        }

        return $scoped;
    }

    private function looksLikeUnrelatedMajorSectionHeading(FragmentPart $part): bool
    {
        if ($part->kind !== FragmentPartKind::Body) {
            return false;
        }

        $firstLine = trim(explode("\n", $part->text)[0]);
        if (mb_strlen($firstLine, 'UTF-8') > 120) {
            return false;
        }

        return preg_match('/^(?:раздел|глава|приложение)\s+\d+/iu', $firstLine) === 1
            && preg_match('/спецификац|оборудован|поставк/iu', $firstLine) !== 1;
    }

    /**
     * @param  list<FragmentPart>  $specHeadingParts
     * @return list<string>
     */
    private function resolveSectionHeadingPath(array $specHeadingParts): array
    {
        $path = [];
        foreach ($specHeadingParts as $part) {
            $line = trim(explode("\n", $part->text)[0]);
            $redacted = $this->redact($line);
            if ($redacted !== '' && ! in_array($redacted, $path, true)) {
                $path[] = mb_substr($redacted, 0, 240, 'UTF-8');
            }
        }

        return array_slice($path, 0, 16);
    }

    /**
     * @param  list<FragmentPart>  $itemParts
     * @param  list<string>  $sectionHeadingPath
     * @return list<string>
     */
    private function resolveItemHeadingPath(
        FragmentManifest $manifest,
        array $itemParts,
        array $sectionHeadingPath,
    ): array {
        $path = $sectionHeadingPath;
        if ($itemParts === []) {
            return $path;
        }

        $targetId = $itemParts[0]->id;
        $targetBlock = $itemParts[0]->blockIndex;

        foreach ($manifest->parts as $part) {
            if ($part->id === $targetId) {
                break;
            }
            if ($part->blockIndex !== $targetBlock || $part->isContextOnly) {
                continue;
            }
            if ($part->kind === FragmentPartKind::TableHeader) {
                continue;
            }

            $firstLine = trim(explode("\n", $part->text)[0]);
            if ($firstLine !== '' && mb_strlen($firstLine, 'UTF-8') <= 160 && preg_match('/^(?:(?:раздел|подраздел|глава|узел|объект)\b|спецификац)/iu', $firstLine) === 1) {
                $redacted = $this->redact($firstLine);
                if ($redacted !== '' && ! in_array($redacted, $path, true)) {
                    $path[] = $redacted;
                }
            }
        }

        return array_slice($path, 0, 16);
    }

    /**
     * Подбирает ТОЛЬКО применимые сноски (того же листа/блока или с явным маркером/ссылкой).
     * Сноска с другого листа/страницы без явной связи НИКОГДА не применяется (S05).
     *
     * @param  list<FragmentPart>  $itemParts
     * @return list<array{fragment_id: string, text: string}>
     */
    private function resolveApplicableFootnotes(
        FragmentManifest $manifest,
        ValidatedClaim $claim,
        array $itemParts,
    ): array {
        if ($itemParts === []) {
            return [];
        }

        $itemBlocks = [];
        $itemPages = [];
        $itemTextParts = [];
        foreach ($itemParts as $part) {
            $itemBlocks[$part->blockIndex] = true;
            if ($part->originalPage !== null) {
                $itemPages[$part->originalPage] = true;
            }
            $itemTextParts[] = $part->text;
        }
        foreach ($claim->evidence as $ev) {
            $itemTextParts[] = $ev['quote'];
        }
        $combinedItemText = implode("\n", $itemTextParts);
        $hasAsteriskRef = str_contains($combinedItemText, '*');

        $applicable = [];
        foreach ($manifest->parts as $part) {
            if ($part->kind !== FragmentPartKind::Footnote) {
                continue;
            }

            $sameBlock = isset($itemBlocks[$part->blockIndex]);
            $samePage = $part->originalPage !== null && isset($itemPages[$part->originalPage]);

            // Жёсткое правило S05: сноска с другого листа/страницы без явной привязки игнорируется!
            if (! $sameBlock && ! $samePage) {
                continue;
            }

            $trimmed = trim($part->text);
            $isAsteriskFootnote = str_starts_with($trimmed, '*');
            $isGeneralNote = preg_match('/^(?:Примечани[ея]\s*:|Сноска\s*:)/iu', $trimmed) === 1;
            $mentionsItemName = $claim->name !== null
                && mb_strlen($claim->name, 'UTF-8') >= 3
                && str_contains(mb_strtolower($trimmed, 'UTF-8'), mb_strtolower(mb_substr($claim->name, 0, 5, 'UTF-8'), 'UTF-8'));

            if (($isAsteriskFootnote && ($hasAsteriskRef || $mentionsItemName)) || $isGeneralNote || $mentionsItemName) {
                $redacted = $this->redact($trimmed);
                if ($redacted !== '') {
                    $applicable[] = [
                        'fragment_id' => $part->id,
                        'text' => mb_substr($redacted, 0, 400, 'UTF-8'),
                    ];
                }
            }
        }

        return array_slice($applicable, 0, 16);
    }

    /**
     * @param  list<ProposalTag>  $tags
     * @param  list<FragmentPart>  $itemParts
     */
    private function resolveBrandAsWritten(ValidatedClaim $claim, array $tags, array $itemParts): ?string
    {
        foreach ($tags as $tag) {
            if ($tag->axis === 'brand' && trim($tag->label) !== '') {
                return mb_substr($this->redact(trim($tag->label)), 0, 120, 'UTF-8');
            }
        }

        $haystack = implode(' ', array_map(static fn (FragmentPart $p): string => $p->text, $itemParts));
        if (preg_match('/(?:марк[аи]\s+|модел[ьи]\s+|тип\s+)([A-Za-zА-Яа-яЁё0-9][A-Za-zА-Яа-яЁё0-9.\-\/ ]{1,48})/u', $haystack, $match) === 1) {
            $candidate = trim($match[1], " \t\n\r.,;()");
            if ($candidate !== '' && ($claim->name === null || mb_strtolower($candidate, 'UTF-8') !== mb_strtolower($claim->name, 'UTF-8'))) {
                return mb_substr($this->redact($candidate), 0, 120, 'UTF-8');
            }
        }

        return null;
    }

    /**
     * @param  list<ProposalTag>  $tags
     * @param  list<FragmentPart>  $itemParts
     * @param  list<array{fragment_id: string, text: string}>  $applicableFootnotes
     * @return array{0: ?bool, 1: ?string}
     */
    private function resolveAlternatives(
        ValidatedClaim $claim,
        array $tags,
        array $itemParts,
        array $applicableFootnotes,
    ): array {
        $sources = array_map(static fn (array $ev): string => $ev['quote'], $claim->evidence);
        foreach ($itemParts as $part) {
            $sources[] = $part->text;
        }
        foreach ($applicableFootnotes as $footnote) {
            $sources[] = $footnote['text'];
        }
        foreach ($tags as $tag) {
            if ($tag->axis === 'requirement_tag') {
                $sources[] = $tag->label;
            }
        }

        $combined = implode("\n", $sources);

        if (preg_match('/(?:без\s+(?:замены|аналогов|эквивалент\p{L}*)|эквивалент\s+не\s+допускается|аналог\s+не\s+допускается)/iu', $combined, $disallowMatch) === 1) {
            return [false, mb_substr($this->redact(trim($disallowMatch[0])), 0, 240, 'UTF-8')];
        }

        if (preg_match('/(?:или\s+эквивалент|допустим\p{L}*\s+(?:эквивалент|аналог)\p{L}*|допускается\s+(?:эквивалент|аналог)\p{L}*|аналог\s+допустим)/iu', $combined, $allowMatch) === 1) {
            return [true, mb_substr($this->redact(trim($allowMatch[0])), 0, 240, 'UTF-8')];
        }

        return [null, null];
    }

    /**
     * @param  list<FragmentPart>  $itemParts
     */
    private function resolveRowRef(array $itemParts): ?string
    {
        foreach ($itemParts as $part) {
            $trimmed = trim($part->text);
            if (preg_match('/^\|?\s*(?:поз\.?\s*)?(\d+(?:\.\d+)*)\s*[.)|\t]/iu', $trimmed, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $headingPath
     * @param  list<FragmentPart>  $itemParts
     */
    private function resolveNodeRef(array $headingPath, array $itemParts, ValidatedClaim $claim): ?string
    {
        $candidates = [...$headingPath];
        foreach ($itemParts as $part) {
            $candidates[] = $part->text;
        }
        foreach ($claim->evidence as $ev) {
            $candidates[] = $ev['quote'];
        }

        foreach ($candidates as $text) {
            if (preg_match('/\b((?:НС|КНС|ВРУ|ГРЩ|ЩО|ШУ|ИТП|ЦТП|ТП|КТП|УУТЭ|ПНС)-\d+[А-ЯA-Z0-9-]*)\b/u', $text, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * @param  array<string, int|string>  $locator
     * @return array{
     *     document_version_id: int,
     *     representation_id: int,
     *     navigation_type: string,
     *     page?: int,
     *     block_index: int,
     *     char_start: int,
     *     char_end: int
     * }
     */
    private function normalizeLocator(array $locator, FragmentManifest $manifest, ?FragmentPart $part): array
    {
        $docVersionId = is_int($locator['document_version_id'] ?? null) ? $locator['document_version_id'] : $manifest->documentVersionId;
        $repId = is_int($locator['representation_id'] ?? null) ? $locator['representation_id'] : $manifest->representationId;
        $navType = is_string($locator['navigation_type'] ?? null)
            ? $locator['navigation_type']
            : ($part !== null ? $part->navigationType->value : $manifest->navigationType->value);
        $blockIndex = is_int($locator['block_index'] ?? null) ? $locator['block_index'] : ($part !== null ? $part->blockIndex : 1);
        $charStart = is_int($locator['char_start'] ?? null) ? $locator['char_start'] : ($part !== null ? $part->charStart : 0);
        $charEnd = is_int($locator['char_end'] ?? null) ? $locator['char_end'] : ($part !== null ? $part->charEnd : 1);

        $normalized = [
            'document_version_id' => $docVersionId,
            'representation_id' => $repId,
            'navigation_type' => $navType,
            'block_index' => $blockIndex,
            'char_start' => $charStart,
            'char_end' => $charEnd,
        ];

        $page = $locator['page'] ?? ($part?->originalPage);
        if (is_int($page) && $page >= 1) {
            $normalized['page'] = $page;
        }

        return $normalized;
    }

    private function redact(string $value): string
    {
        $result = $this->piiRedactor->redactText($value);

        return trim($result->text ?? $value);
    }
}
