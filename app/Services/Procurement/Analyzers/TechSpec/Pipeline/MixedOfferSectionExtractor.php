<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Pipeline;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedClaim;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedTechSpecProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPartKind;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Support\Numbers\DecimalNormalizer;
use ControLlm\Application\Schema\CanonicalJson;
use DomainException;

/**
 * Детерминированный выделитель и валидатор секций `kac` (`section_role_id = 6`)
 * и `marketplace_offer` (`section_role_id = 7`, `source_channel_id = 1..4`:
 * `ozon | wildberries | vendor_kp | price_list`) — включая смешанные файлы
 * рядом с `estimate_ref` (`section_role_id = 8`, `status = ref_only`) без затрагивания `EstimateAnalyzer` (05.2c, S05, S11).
 *
 * Жёсткие инварианты:
 * - Каждая позиция в `kac` / `marketplace_offer` имеет строго `role` ∈ {`offer`, `example`} и `demand_kind = offer_example`.
 * - Исходные изображения (data URI, base64, внешние URL изображений) никогда не републикуются (ст. 1259 ГК РФ).
 * - Очистка ПДн через `PiiRedactor` обязательна до записи в `agelto_intel` (152-ФЗ).
 * - `span_hash` детерминирован для идемпотентной публикации по
 *   `UNIQUE (epoch_month, synthesis_id, section_role_id, section_schema, span_hash)`.
 */
final readonly class MixedOfferSectionExtractor
{
    public const string KAC_SECTION_SCHEMA = DocumentExtractionSchemaValidator::KAC_SECTION_SCHEMA;

    public const string MARKETPLACE_OFFER_SECTION_SCHEMA = DocumentExtractionSchemaValidator::MARKETPLACE_OFFER_SECTION_SCHEMA;

    public const string ESTIMATE_REF_SECTION_SCHEMA = DocumentExtractionSchemaValidator::ESTIMATE_REF_SECTION_SCHEMA;

    public const string DEFAULT_PROMPT_VERSION = 'deterministic:mixed_offer@1';

    /** @var list<string> */
    public const array ALLOWED_OFFER_ROLES = ['offer', 'example'];

    public function __construct(
        private PiiRedactor $piiRedactor = new PiiRedactor,
        private CanonicalUnitRegistry $unitRegistry = new CanonicalUnitRegistry,
        private DocumentExtractionSchemaValidator $schemaValidator = new DocumentExtractionSchemaValidator,
    ) {}

    /**
     * Выделяет секции `estimate_ref` (если передан `$linkedEstimateId`), `kac` и `marketplace_offer`
     * из подготовленного `FragmentManifest` (и опционально обогащает их подтверждёнными `offer`/`example`
     * утверждениями из `ValidatedTechSpecProposal`).
     *
     * @return list<array<string, mixed>>
     */
    public function extract(
        FragmentManifest $manifest,
        string $promptVersion = self::DEFAULT_PROMPT_VERSION,
        ?ValidatedTechSpecProposal $validated = null,
        ?TechSpecReview $review = null,
        ?int $linkedEstimateId = null,
    ): array {
        return $this->extractWithDiagnostics(
            manifest: $manifest,
            promptVersion: $promptVersion,
            validated: $validated,
            review: $review,
            linkedEstimateId: $linkedEstimateId,
        )['sections'];
    }

    /**
     * @return array{
     *     sections: list<array<string, mixed>>,
     *     pii_state: PiiStateCode,
     *     redactor_version: int,
     * }
     */
    public function extractWithDiagnostics(
        FragmentManifest $manifest,
        string $promptVersion = self::DEFAULT_PROMPT_VERSION,
        ?ValidatedTechSpecProposal $validated = null,
        ?TechSpecReview $review = null,
        ?int $linkedEstimateId = null,
    ): array {
        $anyRedacted = false;
        $classified = $this->classifyManifestParts($manifest);

        /** @var array<string, array{role: SectionRoleCode, channel: SourceChannelCode, parts: list<FragmentPart>}> $groups */
        $groups = [];
        /** @var list<FragmentPart> $estimateRefParts */
        $estimateRefParts = [];

        foreach ($manifest->parts as $part) {
            if ($part->isContextOnly) {
                continue;
            }

            $assignment = $classified[$part->id] ?? null;
            if ($assignment === null) {
                $estimateRefParts[] = $part;

                continue;
            }

            $groupKey = $assignment['role']->value.':'.$assignment['channel']->value;
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'role' => $assignment['role'],
                    'channel' => $assignment['channel'],
                    'parts' => [],
                ];
            }
            $groups[$groupKey]['parts'][] = $part;
        }

        // Индексируем опциональные offer/example утверждения из TechSpec-предложения по fragment_id.
        /** @var array<string, list<ValidatedClaim>> $offerClaimsByFragment */
        $offerClaimsByFragment = [];
        $activeClaims = $review !== null ? $review->activeClaims : ($validated !== null ? $validated->claims : []);
        foreach ($activeClaims as $claim) {
            if ($claim->role !== 'offer' && $claim->role !== 'example') {
                continue;
            }
            foreach ($claim->evidence as $ev) {
                $offerClaimsByFragment[$ev['fragment_id']][] = $claim;
            }
        }

        /** @var array<string, int> $partOrder */
        $partOrder = [];
        foreach ($manifest->parts as $idx => $part) {
            $partOrder[$part->id] = $idx;
        }

        uksort($groups, static function (string $a, string $b) use ($groups): int {
            $ga = $groups[$a];
            $gb = $groups[$b];

            return ($ga['role']->value <=> $gb['role']->value)
                ?: ($ga['channel']->value <=> $gb['channel']->value);
        });

        /** @var list<array<string, mixed>> $offerSections */
        $offerSections = [];
        foreach ($groups as $group) {
            $section = $this->buildOfferSection(
                role: $group['role'],
                channel: $group['channel'],
                parts: $group['parts'],
                manifest: $manifest,
                partOrder: $partOrder,
                offerClaimsByFragment: $offerClaimsByFragment,
                promptVersion: $promptVersion,
                anyRedacted: $anyRedacted,
            );
            if ($section !== null) {
                $this->assertOfferSectionAllowed($section);
                $offerSections[] = $section;
            }
        }

        $sections = [];
        if ($linkedEstimateId !== null && $linkedEstimateId > 0 && $offerSections !== []) {
            $sections[] = $this->buildEstimateRefSection(
                estimateId: $linkedEstimateId,
                manifest: $manifest,
                estimateRefParts: $estimateRefParts,
                promptVersion: $promptVersion,
            );
        }

        foreach ($offerSections as $offerSection) {
            $sections[] = $offerSection;
        }

        return [
            'sections' => $sections,
            'pii_state' => $anyRedacted ? PiiStateCode::Redacted : PiiStateCode::Clean,
            'redactor_version' => PiiRedactor::REDACTOR_VERSION,
        ];
    }

    /**
     * Собирает и валидирует полный контейнер `document-extraction/1` для смешанного файла
     * (например, смета `estimate_ref` + секции `kac` / `marketplace_offer`) без изменения `EstimateAnalyzer`.
     *
     * @return array{
     *     envelope: DocumentExtractionEnvelope,
     *     pii_state: PiiStateCode,
     *     redactor_version: int,
     * }|null
     */
    public function buildMixedDocumentEnvelope(
        FragmentManifest $manifest,
        ?int $linkedEstimateId = null,
        string $promptVersion = self::DEFAULT_PROMPT_VERSION,
        ?string $sourceObservedAt = null,
        ?ValidatedTechSpecProposal $validated = null,
        ?TechSpecReview $review = null,
    ): ?array {
        $result = $this->extractWithDiagnostics(
            manifest: $manifest,
            promptVersion: $promptVersion,
            validated: $validated,
            review: $review,
            linkedEstimateId: $linkedEstimateId,
        );

        $hasOfferSection = array_any(
            $result['sections'],
            static fn (array $section): bool => ($section['role'] ?? null) === SectionRoleCode::Kac->key()
                || ($section['role'] ?? null) === SectionRoleCode::MarketplaceOffer->key(),
        );

        if (! $hasOfferSection) {
            return null;
        }

        $envelope = new DocumentExtractionEnvelope(
            sections: $result['sections'],
            coverage: $manifest->coverage->toArray(),
            sourceObservedAt: $sourceObservedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
        );

        $validation = $this->schemaValidator->validateEnvelopeArray($envelope->toArray());
        if (! $validation->valid) {
            $first = $validation->errors[0] ?? null;
            throw new DomainException(sprintf(
                'Mixed offer document-extraction/1 envelope validation failed: %s',
                $first !== null ? $first->message : 'unknown error',
            ));
        }

        return [
            'envelope' => $envelope,
            'pii_state' => $result['pii_state'],
            'redactor_version' => $result['redactor_version'],
        ];
    }

    /**
     * Жёсткая проверка секции `kac` / `marketplace_offer` на соблюдение инварианта `offer`/`example`
     * и запрет републикации исходных изображений.
     *
     * @param  array<string, mixed>  $section
     *
     * @throws DomainException
     */
    public function assertOfferSectionAllowed(array $section): void
    {
        $role = $section['role'] ?? null;
        if ($role !== SectionRoleCode::Kac->key() && $role !== SectionRoleCode::MarketplaceOffer->key()) {
            throw new DomainException(sprintf(
                'Expected section role "kac" or "marketplace_offer", got "%s".',
                is_string($role) ? $role : gettype($role),
            ));
        }

        $result = $this->schemaValidator->validateOfferSection($section);
        if (! $result->valid) {
            $first = $result->errors[0] ?? null;
            throw new DomainException(sprintf(
                'Offer/KAC section invariant violated (%s): %s',
                $first !== null ? $first->path : '$',
                $first !== null ? $first->message : 'validation failed',
            ));
        }
    }

    /**
     * Классифицирует фрагменты манифеста по ролям `marketplace_offer` / `kac` и каналу `SourceChannelCode`.
     *
     * @return array<string, array{role: SectionRoleCode, channel: SourceChannelCode}>
     */
    private function classifyManifestParts(FragmentManifest $manifest): array
    {
        /** @var array<string, array{role: SectionRoleCode, channel: SourceChannelCode}> $assigned */
        $assigned = [];
        /** @var array{block: int, page: ?int, role: SectionRoleCode, channel: SourceChannelCode}|null $activeScope */
        $activeScope = null;

        foreach ($manifest->parts as $part) {
            if ($part->isContextOnly) {
                continue;
            }

            $explicit = $this->detectExplicitRoleAndChannel($part->text);
            if ($explicit !== null) {
                $assigned[$part->id] = $explicit;
                $activeScope = [
                    'block' => $part->blockIndex,
                    'page' => $part->originalPage,
                    'role' => $explicit['role'],
                    'channel' => $explicit['channel'],
                ];

                continue;
            }

            if ($this->looksLikeNonOfferMajorHeading($part)) {
                $activeScope = null;

                continue;
            }

            if ($activeScope !== null) {
                $sameBlock = $part->blockIndex === $activeScope['block'];
                $samePage = $activeScope['page'] !== null && $part->originalPage === $activeScope['page'];
                if ($sameBlock || $samePage) {
                    $assigned[$part->id] = [
                        'role' => $activeScope['role'],
                        'channel' => $activeScope['channel'],
                    ];
                } else {
                    $activeScope = null;
                }
            }
        }

        return $assigned;
    }

    /**
     * @return array{role: SectionRoleCode, channel: SourceChannelCode}|null
     */
    private function detectExplicitRoleAndChannel(string $text): ?array
    {
        $normalized = mb_strtolower($text, 'UTF-8');

        // 1. Явные каналы маркетплейсов (скриншоты / карточки Ozon и Wildberries -> marketplace_offer).
        if (preg_match('/(?:\bozon(?:\.ru)?\b|(?:^|[\s,(«"\':-])озон(?:$|[\s,.)»"\':-]))/u', $normalized) === 1) {
            return [
                'role' => SectionRoleCode::MarketplaceOffer,
                'channel' => SourceChannelCode::Ozon,
            ];
        }

        if (preg_match('/(?:\bwildberries(?:\.ru)?\b|\bwb\.ru\b|вайлдберриз|\bартикул\s+wb\b|\bwb\s+артикул\b|скриншот\s+wb\b)/u', $normalized) === 1) {
            return [
                'role' => SectionRoleCode::MarketplaceOffer,
                'channel' => SourceChannelCode::Wildberries,
            ];
        }

        // 2. Прайс-листы -> kac + price_list.
        if (preg_match('/(?:прайс[\s-]*лист|прейскурант|\bprice[\s-]*list\b)/u', $normalized) === 1) {
            return [
                'role' => SectionRoleCode::Kac,
                'channel' => SourceChannelCode::PriceList,
            ];
        }

        // 3. Конъюнктурный анализ цен (КАЦ) и коммерческие предложения (КП) -> kac + vendor_kp.
        if (preg_match('/(?:коммерческ\p{L}*\s+предложени\p{L}*|конъюнктурн\p{L}*\s+анализ|\bкац\b|\bкп\s*(?:№|от)\b|сч[её]т[\s-]*оферт\p{L}*|обосновани\p{L}*\s+нмцк|оферт\p{L}*\s+поставщик\p{L}*)/u', $normalized) === 1) {
            return [
                'role' => SectionRoleCode::Kac,
                'channel' => SourceChannelCode::VendorKp,
            ];
        }

        return null;
    }

    private function looksLikeNonOfferMajorHeading(FragmentPart $part): bool
    {
        if ($part->kind !== FragmentPartKind::Body) {
            return false;
        }

        $firstLine = trim(explode("\n", $part->text)[0]);
        if ($firstLine === '' || mb_strlen($firstLine, 'UTF-8') > 140) {
            return false;
        }

        return preg_match('/^(?:локальн\p{L}*\s+сметн\p{L}*\s+расч[её]т|сводн\p{L}*\s+сметн\p{L}*\s+расч[её]т|техническ\p{L}*\s+задани\p{L}*|спецификац\p{L}*\s+оборудован|ведомость\s+объ[её]мов\s+работ|проект\s+контракта)\b/iu', $firstLine) === 1;
    }

    /**
     * @param  list<FragmentPart>  $parts
     * @param  array<string, int>  $partOrder
     * @param  array<string, list<ValidatedClaim>>  $offerClaimsByFragment
     * @return array<string, mixed>|null
     */
    private function buildOfferSection(
        SectionRoleCode $role,
        SourceChannelCode $channel,
        array $parts,
        FragmentManifest $manifest,
        array $partOrder,
        array $offerClaimsByFragment,
        string $promptVersion,
        bool &$anyRedacted,
    ): ?array {
        $items = [];
        /** @var array<string, true> $usedFragmentIds */
        $usedFragmentIds = [];
        /** @var array<string, true> $seenSignatures */
        $seenSignatures = [];
        $itemOrdinal = 0;

        $prefix = $role === SectionRoleCode::MarketplaceOffer ? 'mo_'.$channel->key() : 'kac_'.$channel->key();

        // 1. Сначала пробуем извлечь позиции из фрагментов (табличные строки и карточки/абзацы оферт).
        foreach ($parts as $part) {
            if ($part->kind === FragmentPartKind::TableHeader) {
                continue;
            }

            $claimsOnPart = $offerClaimsByFragment[$part->id] ?? [];
            if ($claimsOnPart !== []) {
                foreach ($claimsOnPart as $claim) {
                    $itemOrdinal++;
                    $item = $this->buildItemFromClaim($prefix.'_'.$itemOrdinal, $claim, $channel, $part, $manifest, $anyRedacted);
                    $signature = strtolower($item['name']).'|'.($item['article'] ?? '').'|'.($item['price'] ?? '');
                    if (isset($seenSignatures[$signature])) {
                        continue;
                    }
                    $seenSignatures[$signature] = true;
                    $usedFragmentIds[$part->id] = true;
                    $items[] = $item;
                }

                continue;
            }

            $extracted = $this->extractItemFromFragment($part, $channel, $manifest, $anyRedacted);
            if ($extracted === null) {
                continue;
            }

            $signature = strtolower($extracted['name']).'|'.($extracted['article'] ?? '').'|'.($extracted['price'] ?? '');
            if (isset($seenSignatures[$signature])) {
                continue;
            }
            $seenSignatures[$signature] = true;

            $itemOrdinal++;
            $extracted['id'] = $prefix.'_'.$itemOrdinal;
            $usedFragmentIds[$part->id] = true;
            $items[] = $extracted;
        }

        if ($items === []) {
            return null;
        }

        // Добавляем заголовки той же секции в fragment_span для полноты охвата.
        foreach ($parts as $part) {
            $usedFragmentIds[$part->id] = true;
        }

        $fragmentIds = array_keys($usedFragmentIds);
        usort($fragmentIds, static fn (string $a, string $b): int => ($partOrder[$a] ?? PHP_INT_MAX) <=> ($partOrder[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        $fragmentSpan = [
            'representation_id' => $manifest->representationId,
            'fragment_ids' => $fragmentIds,
            'fragment_count' => count($fragmentIds),
            'first_fragment_id' => $fragmentIds[0],
            'last_fragment_id' => $fragmentIds[count($fragmentIds) - 1],
            'section_role' => $role->key(),
            'source_channel' => $channel->key(),
        ];

        $schema = $role === SectionRoleCode::MarketplaceOffer
            ? self::MARKETPLACE_OFFER_SECTION_SCHEMA
            : self::KAC_SECTION_SCHEMA;

        $spanHash = ContentHash::of(CanonicalJson::encode($fragmentSpan))->hex;

        return [
            'role' => $role->key(),
            'fragment_span' => $fragmentSpan,
            'schema' => $schema,
            'status' => SectionStatusCode::Accepted->key(),
            'null_reason' => null,
            'payload' => [
                'schema' => $schema,
                'source_channel' => $channel->key(),
                'strict_role_invariant' => 'offer_or_example_only',
                'image_republished' => false,
                'items' => $items,
            ],
            'prompt_version' => $promptVersion,
            'span_hash' => $spanHash,
            'estimate_id' => null,
            'source_channel' => $channel->key(),
            'claims_count' => count($items),
            'issues_count' => 0,
        ];
    }

    /**
     * @param  list<FragmentPart>  $estimateRefParts
     * @return array<string, mixed>
     */
    private function buildEstimateRefSection(
        int $estimateId,
        FragmentManifest $manifest,
        array $estimateRefParts,
        string $promptVersion,
    ): array {
        $refParts = $estimateRefParts !== [] ? $estimateRefParts : $manifest->nonContextParts();
        $fragmentIds = array_map(static fn (FragmentPart $p): string => $p->id, $refParts);

        $fragmentSpan = [
            'representation_id' => $manifest->representationId,
            'fragment_ids' => $fragmentIds,
            'fragment_count' => count($fragmentIds),
            'first_fragment_id' => $fragmentIds[0] ?? null,
            'last_fragment_id' => $fragmentIds !== [] ? $fragmentIds[count($fragmentIds) - 1] : null,
            'section_role' => SectionRoleCode::EstimateRef->key(),
            'estimate_id' => $estimateId,
        ];

        return [
            'role' => SectionRoleCode::EstimateRef->key(),
            'fragment_span' => $fragmentSpan,
            'schema' => self::ESTIMATE_REF_SECTION_SCHEMA,
            'status' => SectionStatusCode::RefOnly->key(),
            'null_reason' => null,
            'payload' => null,
            'prompt_version' => $promptVersion,
            'span_hash' => ContentHash::of(CanonicalJson::encode($fragmentSpan))->hex,
            'estimate_id' => $estimateId,
            'source_channel' => null,
            'claims_count' => 0,
            'issues_count' => 0,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     brand_as_written: ?string,
     *     model: ?string,
     *     article: ?string,
     *     price: ?string,
     *     currency: ?string,
     *     quantity: ?string,
     *     unit_raw: ?string,
     *     canonical_unit_code: ?string,
     *     unit_id: int,
     *     dimension: ?string,
     *     base_si_unit: ?string,
     *     value_si: ?string,
     *     packaging: ?string,
     *     source_channel: string,
     *     role: 'offer'|'example',
     *     demand_kind: string,
     *     image_republished: false,
     *     evidence: list<array{fragment_id: string, quote: string, locator: array<string, int|string>}>
     * }
     */
    private function buildItemFromClaim(
        string $id,
        ValidatedClaim $claim,
        SourceChannelCode $channel,
        FragmentPart $part,
        FragmentManifest $manifest,
        bool &$anyRedacted,
    ): array {
        $sanitizedText = $this->sanitizeNoImages($part->text);
        $redactedPartText = $this->redact($sanitizedText, $anyRedacted);
        $name = $this->redact($this->sanitizeNoImages($claim->name ?? $claim->item), $anyRedacted);
        [$price, $currency] = $this->extractPriceAndCurrency($sanitizedText);
        $article = $this->extractArticle($sanitizedText);
        [$brand, $model] = $this->extractBrandAndModel($sanitizedText, $name);
        $packaging = $this->extractPackaging($sanitizedText, $anyRedacted);
        $offerRole = $claim->role === 'example' ? 'example' : 'offer';

        $evidence = [];
        foreach ($claim->evidence as $ev) {
            $quote = $this->redact($this->sanitizeNoImages($ev['quote']), $anyRedacted);
            if ($quote === '') {
                $quote = mb_substr($redactedPartText, 0, 360, 'UTF-8');
            }
            $evidence[] = [
                'fragment_id' => $ev['fragment_id'],
                'quote' => mb_substr($quote, 0, 400, 'UTF-8'),
                'locator' => $this->normalizeLocator($ev['locator'], $manifest, $part),
            ];
        }

        if ($evidence === []) {
            $evidence[] = [
                'fragment_id' => $part->id,
                'quote' => mb_substr($redactedPartText, 0, 400, 'UTF-8'),
                'locator' => $this->normalizeLocator($part->locator(), $manifest, $part),
            ];
        }

        return [
            'id' => $id,
            'name' => mb_substr($name !== '' ? $name : $id, 0, 240, 'UTF-8'),
            'brand_as_written' => $brand !== null ? mb_substr($this->redact($brand, $anyRedacted), 0, 120, 'UTF-8') : null,
            'model' => $model !== null ? mb_substr($this->redact($model, $anyRedacted), 0, 120, 'UTF-8') : null,
            'article' => $article !== null ? mb_substr($this->redact($article, $anyRedacted), 0, 80, 'UTF-8') : null,
            'price' => $price,
            'currency' => $currency,
            'quantity' => $claim->valueKind === 'quantity' ? $claim->valueRaw : '1',
            'unit_raw' => $claim->unitRaw !== '' ? $claim->unitRaw : 'шт',
            'canonical_unit_code' => $claim->canonicalUnitCode(),
            'unit_id' => $claim->unitId(),
            'dimension' => $claim->dimension(),
            'base_si_unit' => $claim->normalizedValue->baseSiUnit,
            'value_si' => $claim->valueSi(),
            'packaging' => $packaging,
            'source_channel' => $channel->key(),
            'role' => $offerRole,
            'demand_kind' => DemandKind::OfferExample->value,
            'image_republished' => false,
            'evidence' => $evidence,
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     brand_as_written: ?string,
     *     model: ?string,
     *     article: ?string,
     *     price: ?string,
     *     currency: ?string,
     *     quantity: ?string,
     *     unit_raw: ?string,
     *     canonical_unit_code: ?string,
     *     unit_id: int,
     *     dimension: ?string,
     *     base_si_unit: ?string,
     *     value_si: ?string,
     *     packaging: ?string,
     *     source_channel: string,
     *     role: 'offer'|'example',
     *     demand_kind: string,
     *     image_republished: false,
     *     evidence: list<array{fragment_id: string, quote: string, locator: array<string, int|string>}>
     * }|null
     */
    private function extractItemFromFragment(
        FragmentPart $part,
        SourceChannelCode $channel,
        FragmentManifest $manifest,
        bool &$anyRedacted,
    ): ?array {
        $sanitized = $this->sanitizeNoImages($part->text);
        if (trim($sanitized) === '') {
            return null;
        }

        [$price, $currency] = $this->extractPriceAndCurrency($sanitized);
        $article = $this->extractArticle($sanitized);
        [$quantity, $unitRaw] = $this->extractQuantityAndUnit($sanitized, $part->kind === FragmentPartKind::TableRow);
        $packaging = $this->extractPackaging($sanitized, $anyRedacted);

        // Пропускаем чисто заголовочные фрагменты без цены, артикула и количества.
        if ($price === null && $article === null && $quantity === null) {
            return null;
        }

        $name = $this->extractOfferName($sanitized, $part->kind === FragmentPartKind::TableRow, $anyRedacted);
        if ($name === '') {
            return null;
        }

        [$brand, $model] = $this->extractBrandAndModel($sanitized, $name);
        $offerRole = $this->resolveOfferRole($sanitized);

        $resolvedQuantity = $quantity ?? '1';
        $resolvedUnit = $unitRaw ?? 'шт';
        $normalized = $this->unitRegistry->normalize($resolvedQuantity, $resolvedUnit);

        $quote = $this->redact($sanitized, $anyRedacted);
        if ($quote === '') {
            $quote = $name;
        }

        return [
            'id' => 'pending',
            'name' => mb_substr($name, 0, 240, 'UTF-8'),
            'brand_as_written' => $brand !== null ? mb_substr($this->redact($brand, $anyRedacted), 0, 120, 'UTF-8') : null,
            'model' => $model !== null ? mb_substr($this->redact($model, $anyRedacted), 0, 120, 'UTF-8') : null,
            'article' => $article !== null ? mb_substr($this->redact($article, $anyRedacted), 0, 80, 'UTF-8') : null,
            'price' => $price,
            'currency' => $currency,
            'quantity' => $resolvedQuantity,
            'unit_raw' => $resolvedUnit,
            'canonical_unit_code' => $normalized->canonicalUnitCode,
            'unit_id' => $normalized->unitId,
            'dimension' => $normalized->dimension,
            'base_si_unit' => $normalized->baseSiUnit,
            'value_si' => $normalized->valueSi,
            'packaging' => $packaging,
            'source_channel' => $channel->key(),
            'role' => $offerRole,
            'demand_kind' => DemandKind::OfferExample->value,
            'image_republished' => false,
            'evidence' => [
                [
                    'fragment_id' => $part->id,
                    'quote' => mb_substr($quote, 0, 400, 'UTF-8'),
                    'locator' => $this->normalizeLocator($part->locator(), $manifest, $part),
                ],
            ],
        ];
    }

    /**
     * Удаляет встроенные изображения (data URI, HTML img, markdown images) и внешние URL
     * ради соблюдения ст. 1259 ГК РФ (запрет републикации исходных изображений).
     */
    private function sanitizeNoImages(string $text): string
    {
        $clean = preg_replace('/data:image\/[a-z0-9.+-]+;base64,[a-z0-9+\/=\s]+/i', '[изображение исключено]', $text) ?? $text;
        $clean = preg_replace('/!\[[^\]]*\]\([^)]+\)/u', '[изображение исключено]', $clean) ?? $clean;
        $clean = preg_replace('/<img\b[^>]*>/iu', '[изображение исключено]', $clean) ?? $clean;
        $clean = preg_replace('/https?:\/\/\S+/iu', '[ссылка исключена]', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractPriceAndCurrency(string $text): array
    {
        // Сначала ищем явную сумму с валютой (18 450 ₽, 12 500,50 руб., 150 USD, 99.90 EUR).
        if (preg_match('/(?:цена\s*[:=-]?\s*)?(\d{1,3}(?:[ \x{00A0}]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)\s*(₽|руб(?:\.|лей|ля)?|RUB|\$|USD|€|EUR)/iu', $text, $match) === 1) {
            $rawNumber = str_replace(["\u{00A0}", ' '], '', $match[1]);
            $normalized = DecimalNormalizer::normalize($rawNumber);
            if ($normalized !== null) {
                $currencyToken = mb_strtolower($match[2], 'UTF-8');
                $currency = match (true) {
                    str_starts_with($currencyToken, 'руб'), $currencyToken === '₽', $currencyToken === 'rub' => 'RUB',
                    $currencyToken === '$', $currencyToken === 'usd' => 'USD',
                    $currencyToken === '€', $currencyToken === 'eur' => 'EUR',
                    default => 'RUB',
                };

                return [$normalized, $currency];
            }
        }

        // Если указано "Цена: 18450" без символа валюты.
        if (preg_match('/(?:цена|стоимость)\s*[:=-]\s*(\d{1,3}(?:[ \x{00A0}]\d{3})*(?:[.,]\d{1,2})?)/iu', $text, $match) === 1) {
            $rawNumber = str_replace(["\u{00A0}", ' '], '', $match[1]);
            $normalized = DecimalNormalizer::normalize($rawNumber);
            if ($normalized !== null) {
                return [$normalized, 'RUB'];
            }
        }

        return [null, null];
    }

    private function extractArticle(string $text): ?string
    {
        if (preg_match('/(?<![\p{L}\d])(?:артикул|арт\.|арт(?=\s*[:#№=\d])|sku|код\s+товара)\s*(?:wb|ozon)?\s*[:#№=-]?\s*([A-Za-zА-Яа-яЁё0-9][A-Za-zА-Яа-яЁё0-9._\/-]{2,48})/iu', $text, $match) === 1) {
            return trim($match[1], " \t\n\r.,;()");
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractBrandAndModel(string $text, string $name): array
    {
        $brand = null;
        $model = null;

        if (preg_match('/(?:бренд|марк[аи]|производитель)\s*[:=-]\s*([^|\n;,]{2,64})/iu', $text, $match) === 1) {
            $brand = trim($match[1]);
        }

        if (preg_match('/(?:модел[ьи]|тип)\s*[:=-]\s*([^|\n;,]{2,64})/iu', $text, $match) === 1) {
            $model = trim($match[1]);
        }

        if ($brand === null && preg_match('/\b([A-Z][A-Za-z0-9]{1,24}(?:\s+[A-Z0-9][A-Za-z0-9.\-\/]{1,24}){0,2})\b/u', $name, $match) === 1) {
            $candidate = trim($match[1]);
            if (! in_array(strtolower($candidate), ['ozon', 'wildberries', 'wb', 'rub', 'usd', 'eur', 'sku'], true)) {
                $brand = $candidate;
            }
        }

        return [$brand, $model];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractQuantityAndUnit(string $text, bool $isTableRow): array
    {
        if ($isTableRow) {
            $cells = array_map('trim', explode('|', trim($text, '|')));
            for ($i = 0, $count = count($cells); $i < $count; $i++) {
                $cell = $cells[$i];
                if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(шт\.?|упак\.?|компл\.?|м\.?|м2|м²|м3|м³|кг|т|л|пог\.?\s*м|пар|набор)$/iu', $cell, $m) === 1) {
                    $qty = DecimalNormalizer::normalize($m[1]);
                    if ($qty !== null) {
                        return [$qty, rtrim($m[2], '.')];
                    }
                }
                if ($i + 1 < $count
                    && preg_match('/^\d+(?:[.,]\d+)?$/', $cell) === 1
                    && preg_match('/^(шт\.?|упак\.?|компл\.?|м\.?|м2|м²|м3|м³|кг|т|л|пог\.?\s*м|пар|набор)$/iu', $cells[$i + 1]) === 1) {
                    $qty = DecimalNormalizer::normalize($cell);
                    if ($qty !== null) {
                        return [$qty, rtrim($cells[$i + 1], '.')];
                    }
                }
            }
        }

        if (preg_match('/(?:кол-во|количество|за|в\s+комплекте|партия)\s*[:=-]?\s*(\d+(?:[.,]\d+)?)\s*(шт\.?|упак\.?|компл\.?|м\.?|м2|м²|м3|м³|кг|т|л|набор)/iu', $text, $match) === 1) {
            $qty = DecimalNormalizer::normalize($match[1]);
            if ($qty !== null) {
                return [$qty, rtrim($match[2], '.')];
            }
        }

        if (preg_match('/(?:\/|\bза\s+)(?:1\s*)?(шт\.?|упак\.?|компл\.?|м\.?|кг|л|т)/iu', $text, $match) === 1) {
            return ['1', rtrim($match[1], '.')];
        }

        return [null, null];
    }

    private function extractPackaging(string $text, bool &$anyRedacted): ?string
    {
        if (preg_match('/((?:упаковк[аиеу]|упак\.?|коробк[аиеу]|бухт[аы]|фасовк[аиеу]|в\s+упаковке)\s*[:=-]?\s*[^|\n;]{2,64})/iu', $text, $match) === 1) {
            $cleaned = $this->redact(trim($match[1], " \t\n\r.,;()"), $anyRedacted);

            return $cleaned !== '' ? mb_substr($cleaned, 0, 120, 'UTF-8') : null;
        }

        return null;
    }

    private function extractOfferName(string $sanitized, bool $isTableRow, bool &$anyRedacted): string
    {
        if ($isTableRow) {
            $cells = array_values(array_filter(
                array_map('trim', explode('|', trim($sanitized, '|'))),
                static fn (string $c): bool => $c !== '',
            ));
            foreach ($cells as $cell) {
                if (preg_match('/^\d+(?:\.\d+)*\.?$/', $cell) === 1) {
                    continue;
                }
                if (preg_match('/^(?:ozon|wildberries|wb|кп|кац|прайс-лист)$/iu', $cell) === 1) {
                    continue;
                }
                if (mb_strlen($cell, 'UTF-8') >= 3) {
                    return $this->redact($cell, $anyRedacted);
                }
            }
        }

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $sanitized)),
            static fn (string $line): bool => $line !== '',
        ));

        foreach ($lines as $line) {
            if (preg_match('/^(?:товар|наименование|позиция)\s*[:=-]\s*(.+)$/iu', $line, $m) === 1) {
                $candidate = $this->redact(trim($m[1]), $anyRedacted);
                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }

        foreach ($lines as $line) {
            if (preg_match('/^(?:скриншот|коммерческ|конъюнктурн|прайс[\s-]*лист|ozon\b|wildberries\b|кп\s*№|кац\b)/iu', $line) === 1) {
                continue;
            }
            $candidate = $this->redact($line, $anyRedacted);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return $lines !== [] ? $this->redact($lines[0], $anyRedacted) : '';
    }

    /**
     * Возвращает строго `offer` или `example` — никогда `required`.
     *
     * @return 'offer'|'example'
     */
    private function resolveOfferRole(string $text): string
    {
        if (preg_match('/(?:пример|образец|аналог|эквивалент|ориентир|справочн)/iu', $text) === 1) {
            return 'example';
        }

        return 'offer';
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
        if ($charEnd <= $charStart) {
            $charEnd = $charStart + 1;
        }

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

    private function redact(string $value, bool &$anyRedacted): string
    {
        $result = $this->piiRedactor->redactText($value);
        if ($result->wasRedacted()) {
            $anyRedacted = true;
        }

        return trim($result->text ?? $value);
    }
}
