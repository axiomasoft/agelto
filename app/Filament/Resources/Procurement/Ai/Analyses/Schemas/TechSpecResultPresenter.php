<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\Analyses\Schemas;

use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\NullReason;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Models\Procurement\Ai\Analysis;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisReviewRepository;
use App\Repositories\Procurement\Document\DocumentActionRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use ControLlm\Application\Schema\CanonicalJson;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Рендерер проверенного обзора ТЗ (`intel-pointer/1`, `tech-spec-review/2`) и legacy `tech_spec_summary/1`
 * для карточки анализа (`AnalysisResultSection`).
 *
 * Строго без прямого SQL: чтение синтезов идёт через `IntelSynthesisRepository::loadForAnalysisView()`,
 * проверка состояния исходников — через `AnalysisReviewRepository::sourceAvailability()`,
 * ссылка на документ выводится исключительно при наличии `DocumentPermission::View`.
 * Весь внешний текст проходит через `e()` внутри `HtmlString`.
 */
final class TechSpecResultPresenter
{
    public const string LEGACY_SUMMARY_SCHEMA = 'tech_spec_summary/1';

    /**
     * @return list<Section|TextEntry>
     */
    public static function renderIntelPointer(Analysis $record, IntelPointerProjection $pointer): array
    {
        $loaded = app(IntelSynthesisRepository::class)->loadForAnalysisView(
            pointer: $pointer,
            expectedDocumentVersionId: $record->document_version_id,
        );

        $documentUrl = self::authorizedDocumentUrl($record);
        $representationId = self::extractRepresentationId($loaded['payload']);
        $sourceState = app(AnalysisReviewRepository::class)->sourceAvailability(
            documentVersionId: $record->document_version_id,
            representationId: $representationId,
        );

        $sections = [];

        if ($loaded['status'] !== 'loaded') {
            $sections[] = self::degradedBannerSection($loaded, $pointer, $documentUrl, $sourceState);

            return $sections;
        }

        $sections[] = self::overviewMetaSection($loaded, $pointer, $documentUrl, $sourceState);

        $payloadSections = self::extractPayloadSections($loaded['payload']);
        $dbSections = $loaded['sections'];
        /** @var array<string, list<array<string, mixed>>> $payloadQueues */
        $payloadQueues = [];
        foreach ($payloadSections as $payloadSection) {
            $key = self::payloadSectionMatchKey($payloadSection);
            $payloadQueues[$key][] = $payloadSection;
        }

        $index = 0;
        foreach ($dbSections as $dbSection) {
            $key = $dbSection['role']->key()."\0".$dbSection['section_schema']."\0".strtolower($dbSection['span_hash']);
            $payloadSection = null;
            if (isset($payloadQueues[$key]) && $payloadQueues[$key] !== []) {
                $payloadSection = array_shift($payloadQueues[$key]);
                if ($payloadQueues[$key] === []) {
                    unset($payloadQueues[$key]);
                }
            }
            $sections[] = self::renderExtractionSection(
                index: $index,
                record: $record,
                dbSection: $dbSection,
                payloadSection: $payloadSection,
                documentUrl: $documentUrl,
                sourceState: $sourceState,
            );
            $index++;
        }

        foreach ($payloadQueues as $remaining) {
            foreach ($remaining as $payloadSection) {
                $sections[] = self::renderExtractionSection(
                    index: $index,
                    record: $record,
                    dbSection: null,
                    payloadSection: $payloadSection,
                    documentUrl: $documentUrl,
                    sourceState: $sourceState,
                );
                $index++;
            }
        }

        return $sections;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return list<Section|TextEntry>
     */
    public static function renderInlineTechSpecReview(Analysis $record, array $raw): array
    {
        $documentUrl = self::authorizedDocumentUrl($record);
        $repId = is_int($raw['representation_id'] ?? null) ? $raw['representation_id'] : null;
        $sourceState = app(AnalysisReviewRepository::class)->sourceAvailability(
            documentVersionId: $record->document_version_id,
            representationId: $repId,
        );

        return [
            self::renderTechSpecReviewBody(
                keyPrefix: 'inline_review',
                title: 'Проверенный обзор ТЗ (tech-spec-review/2)',
                record: $record,
                reviewPayload: $raw,
                nullReason: null,
                promptVersion: null,
                documentUrl: $documentUrl,
                sourceState: $sourceState,
            ),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return list<Section|TextEntry>
     */
    public static function renderLegacyTechSpecSummary(array $raw): array
    {
        $objectName = is_string($raw['object_name'] ?? null) && trim($raw['object_name']) !== ''
            ? trim($raw['object_name'])
            : null;
        $executiveSummary = is_string($raw['executive_summary'] ?? null)
            ? trim($raw['executive_summary'])
            : '';

        $entries = [
            TextEntry::make('legacy_provenance_warning')
                ->label('Статус доказательности')
                ->badge()
                ->color('warning')
                ->state('Ограниченная доказательность (устаревший формат tech_spec_summary/1)')
                ->columnSpanFull(),
            TextEntry::make('legacy_provenance_note')
                ->hiddenLabel()
                ->state('Результат получен в устаревшем формате резюме без проверенных ссылок на фрагменты источника и нормализованных утверждений.')
                ->columnSpanFull(),
            TextEntry::make('legacy_object_name')
                ->label('Объект')
                ->state($objectName)
                ->placeholder('—')
                ->columnSpanFull(),
            TextEntry::make('legacy_executive_summary')
                ->label('Краткое резюме')
                ->state($executiveSummary !== '' ? $executiveSummary : null)
                ->placeholder('—')
                ->columnSpanFull(),
        ];

        $deadlines = self::normalizeLegacyMapList($raw['deadlines'] ?? null, ['label', 'value', 'source_location']);
        if ($deadlines !== []) {
            $entries[] = TextEntry::make('legacy_deadlines')
                ->label('Сроки')
                ->html()
                ->state(self::renderLegacyListHtml($deadlines, static function (array $item): string {
                    $line = '<strong>'.e($item['label']).':</strong> '.e($item['value']);
                    if ($item['source_location'] !== '') {
                        $line .= ' <span class="text-xs text-gray-500">('.e($item['source_location']).')</span>';
                    }

                    return $line;
                }))
                ->columnSpanFull();
        }

        $requirements = self::normalizeLegacyMapList($raw['key_requirements'] ?? null, ['category', 'text', 'source_location']);
        if ($requirements !== []) {
            $entries[] = TextEntry::make('legacy_key_requirements')
                ->label('Ключевые требования')
                ->html()
                ->state(self::renderLegacyListHtml($requirements, static function (array $item): string {
                    $prefix = $item['category'] !== '' ? '<strong>['.e($item['category']).']</strong> ' : '';
                    $line = $prefix.e($item['text']);
                    if ($item['source_location'] !== '') {
                        $line .= ' <span class="text-xs text-gray-500">('.e($item['source_location']).')</span>';
                    }

                    return $line;
                }))
                ->columnSpanFull();
        }

        $materials = self::normalizeStringList($raw['materials_and_equipment'] ?? null);
        if ($materials !== []) {
            $entries[] = TextEntry::make('legacy_materials')
                ->label('Материалы и оборудование')
                ->html()
                ->state(self::renderPlainBulletsHtml($materials))
                ->columnSpanFull();
        }

        $compliance = self::normalizeStringList($raw['compliance_and_warranty'] ?? null);
        if ($compliance !== []) {
            $entries[] = TextEntry::make('legacy_compliance')
                ->label('Соответствие и гарантии')
                ->html()
                ->state(self::renderPlainBulletsHtml($compliance))
                ->columnSpanFull();
        }

        $risks = self::normalizeLegacyMapList($raw['risks'] ?? null, ['severity', 'description', 'source_location']);
        if ($risks !== []) {
            $entries[] = TextEntry::make('legacy_risks')
                ->label('Риски')
                ->html()
                ->state(self::renderLegacyListHtml($risks, static function (array $item): string {
                    $sev = match ($item['severity']) {
                        'high' => 'Высокий',
                        'medium' => 'Средний',
                        'low' => 'Низкий',
                        default => $item['severity'],
                    };
                    $line = '<strong>['.e($sev).']</strong> '.e($item['description']);
                    if ($item['source_location'] !== '') {
                        $line .= ' <span class="text-xs text-gray-500">('.e($item['source_location']).')</span>';
                    }

                    return $line;
                }))
                ->columnSpanFull();
        }

        return [
            Section::make('Резюме ТЗ (устаревший формат)')
                ->compact()
                ->collapsible()
                ->schema($entries),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $raw
     */
    public static function isLegacyTechSpecSummary(array $raw): bool
    {
        return ($raw['schema_version'] ?? null) === self::LEGACY_SUMMARY_SCHEMA
            && is_string($raw['executive_summary'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $loaded
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function degradedBannerSection(
        array $loaded,
        IntelPointerProjection $pointer,
        ?string $documentUrl,
        array $sourceState,
    ): Section {
        $error = is_string($loaded['error'] ?? null)
            ? $loaded['error']
            : 'Полный обзор документа временно недоступен.';

        $entries = [
            TextEntry::make('intel_degraded_status')
                ->label('Состояние загрузки обзора')
                ->badge()
                ->color('warning')
                ->state('Ограниченный режим (без полного тела обзора)')
                ->columnSpanFull(),
            TextEntry::make('intel_degraded_reason')
                ->label('Причина')
                ->state($error)
                ->columnSpanFull(),
            TextEntry::make('intel_degraded_schema')
                ->label('Версия формата')
                ->state($pointer->schema.' / '.$pointer->schemaVersion),
            TextEntry::make('intel_degraded_synthesis_id')
                ->label('Идентификатор синтеза')
                ->state($pointer->synthesisId->value),
            TextEntry::make('intel_degraded_epoch')
                ->label('Период синтеза')
                ->state($pointer->epochMonth),
            TextEntry::make('intel_degraded_pii')
                ->label('Статус ПДн (152-ФЗ)')
                ->badge()
                ->state($pointer->piiState->label()),
            TextEntry::make('intel_degraded_storage')
                ->label('Хранение')
                ->state($pointer->payloadStorage->label()),
        ];

        $sourceNotice = self::sourceFallbackNotice($sourceState);
        if ($sourceNotice !== null) {
            $entries[] = TextEntry::make('intel_degraded_source_notice')
                ->label('Доступность исходника')
                ->state($sourceNotice)
                ->columnSpanFull();
        }

        if ($documentUrl !== null) {
            $entries[] = TextEntry::make('intel_degraded_document_link')
                ->label('Исходный документ')
                ->html()
                ->state(new HtmlString(
                    '<a href="'.e($documentUrl).'" class="text-primary-600 underline">Открыть карточку документа</a>'
                ))
                ->columnSpanFull();
        }

        $rawDbSections = is_array($loaded['sections'] ?? null) ? $loaded['sections'] : [];
        /** @var list<array<string, mixed>> $typedDbSections */
        $typedDbSections = array_values(array_filter($rawDbSections, static fn (mixed $item): bool => is_array($item)));
        $sectionsSummaryHtml = self::renderSectionsSummaryHtml($typedDbSections, $pointer->sectionsSummary);
        if ($sectionsSummaryHtml !== null) {
            $entries[] = TextEntry::make('intel_degraded_sections')
                ->label('Сводка секций по квитанции')
                ->html()
                ->state($sectionsSummaryHtml)
                ->columnSpanFull();
        }

        return Section::make('Обзор документа (ограниченный режим)')
            ->compact()
            ->collapsible()
            ->columns(3)
            ->schema($entries);
    }

    /**
     * @param  array<string, mixed>  $loaded
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function overviewMetaSection(
        array $loaded,
        IntelPointerProjection $pointer,
        ?string $documentUrl,
        array $sourceState,
    ): Section {
        $coverage = is_array($loaded['coverage'] ?? null) ? $loaded['coverage'] : [];
        $coverageSummary = self::formatCoverageSummary($coverage);

        $entries = [
            TextEntry::make('intel_schema_version')
                ->label('Версия формата')
                ->state($pointer->schema.' → '.$pointer->schemaVersion),
            TextEntry::make('intel_synthesis_id')
                ->label('Идентификатор синтеза')
                ->state($pointer->synthesisId->value),
            TextEntry::make('intel_epoch_month')
                ->label('Период синтеза')
                ->state($pointer->epochMonth),
            TextEntry::make('intel_pii_state')
                ->label('Обезличивание (152-ФЗ)')
                ->badge()
                ->color('success')
                ->state($pointer->piiState->label()),
            TextEntry::make('intel_coverage')
                ->label('Охват документа')
                ->state($coverageSummary)
                ->columnSpan(2),
        ];

        $sourceNotice = self::sourceFallbackNotice($sourceState);
        if ($sourceNotice !== null) {
            $entries[] = TextEntry::make('intel_source_fallback')
                ->label('Доступность исходного файла')
                ->badge()
                ->color('warning')
                ->state($sourceNotice)
                ->columnSpanFull();
        }

        if ($documentUrl !== null) {
            $entries[] = TextEntry::make('intel_document_link')
                ->label('Документ-источник')
                ->html()
                ->state(new HtmlString(
                    '<a href="'.e($documentUrl).'" class="text-primary-600 underline">Открыть документ закупки</a>'
                ))
                ->columnSpanFull();
        }

        return Section::make('Проверенный обзор документа (agelto_intel)')
            ->compact()
            ->collapsible()
            ->columns(3)
            ->schema($entries);
    }

    /**
     * @param  array<string, mixed>|null  $dbSection
     * @param  array<string, mixed>|null  $payloadSection
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function renderExtractionSection(
        int $index,
        Analysis $record,
        ?array $dbSection,
        ?array $payloadSection,
        ?string $documentUrl,
        array $sourceState,
    ): Section {
        $role = $dbSection['role'] ?? null;
        if (! $role instanceof SectionRoleCode) {
            $roleKey = is_string($payloadSection['role'] ?? null) ? $payloadSection['role'] : 'other';
            $role = self::tryRoleFromKey($roleKey);
        }

        $status = $dbSection['status'] ?? null;
        if (! $status instanceof SectionStatusCode) {
            $statusKey = is_string($payloadSection['status'] ?? null) ? $payloadSection['status'] : 'accepted';
            $status = self::tryStatusFromKey($statusKey);
        }

        $nullReasonRaw = $dbSection['null_reason'] ?? null;
        $nullReason = $nullReasonRaw instanceof NullReason ? $nullReasonRaw : null;
        if ($nullReason === null && is_string($payloadSection['null_reason'] ?? null)) {
            $nullReason = NullReason::tryFrom($payloadSection['null_reason']);
        }

        $sectionSchema = is_string($dbSection['section_schema'] ?? null)
            ? $dbSection['section_schema']
            : (is_string($payloadSection['schema'] ?? null) ? $payloadSection['schema'] : 'unknown');

        $promptVersion = is_string($dbSection['prompt_version'] ?? null)
            ? $dbSection['prompt_version']
            : (is_string($payloadSection['prompt_version'] ?? null) ? $payloadSection['prompt_version'] : null);

        $title = sprintf('%s · %s (%s)', $role->label(), $status->label(), $sectionSchema);
        $innerPayload = is_array($payloadSection['payload'] ?? null) ? $payloadSection['payload'] : null;

        if ($innerPayload !== null && (
            $sectionSchema === 'tech-spec-review/2'
            || is_array($innerPayload['sentences'] ?? null)
            || is_array($innerPayload['active_claims'] ?? null)
        )) {
            return self::renderTechSpecReviewBody(
                keyPrefix: 'sec_'.$index,
                title: $title,
                record: $record,
                reviewPayload: $innerPayload,
                nullReason: $nullReason,
                promptVersion: $promptVersion,
                documentUrl: $documentUrl,
                sourceState: $sourceState,
            );
        }

        $entries = [
            TextEntry::make("sec_{$index}_status")
                ->label('Статус секции')
                ->badge()
                ->state($status->label()),
            TextEntry::make("sec_{$index}_schema")
                ->label('Схема секции')
                ->state($sectionSchema),
            TextEntry::make("sec_{$index}_null_reason")
                ->label('Причина отсутствия значения')
                ->badge()
                ->color('warning')
                ->state($nullReason?->label())
                ->placeholder('—'),
        ];

        if ($promptVersion !== null && $promptVersion !== '') {
            $entries[] = TextEntry::make("sec_{$index}_prompt")
                ->label('Версия промпта')
                ->state($promptVersion);
        }

        return Section::make($title)
            ->compact()
            ->collapsible()
            ->columns(3)
            ->schema($entries);
    }

    /**
     * @param  array<array-key, mixed>  $reviewPayload
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function renderTechSpecReviewBody(
        string $keyPrefix,
        string $title,
        Analysis $record,
        array $reviewPayload,
        ?NullReason $nullReason,
        ?string $promptVersion,
        ?string $documentUrl,
        array $sourceState,
    ): Section {
        $summaryText = is_string($reviewPayload['summary_text'] ?? null)
            ? trim($reviewPayload['summary_text'])
            : '';

        $hasGaps = (bool) ($reviewPayload['has_gaps'] ?? false);
        $withdrawn = is_array($reviewPayload['withdrawn_claims'] ?? null) ? $reviewPayload['withdrawn_claims'] : [];
        $dropped = is_array($reviewPayload['dropped_phrases'] ?? null) ? $reviewPayload['dropped_phrases'] : [];
        $sentences = is_array($reviewPayload['sentences'] ?? null) ? $reviewPayload['sentences'] : [];
        $activeClaims = is_array($reviewPayload['active_claims'] ?? null) ? $reviewPayload['active_claims'] : [];
        $coverage = is_array($reviewPayload['coverage'] ?? null) ? $reviewPayload['coverage'] : [];

        $entries = [
            TextEntry::make("{$keyPrefix}_summary")
                ->label('Проверенная сводка')
                ->state($summaryText !== '' ? $summaryText : 'Нет подтверждённых утверждений')
                ->columnSpanFull(),
            TextEntry::make("{$keyPrefix}_gaps")
                ->label('Пробелы охвата')
                ->badge()
                ->color($hasGaps ? 'warning' : 'success')
                ->state($hasGaps ? 'Есть пробелы охвата' : 'Пробелов нет'),
            TextEntry::make("{$keyPrefix}_claims_count")
                ->label('Подтверждённых утверждений')
                ->state((string) count($activeClaims)),
            TextEntry::make("{$keyPrefix}_null_reason")
                ->label('Причина пропуска (null_reason)')
                ->badge()
                ->color('warning')
                ->state($nullReason?->label())
                ->placeholder('—'),
        ];

        if ($promptVersion !== null && $promptVersion !== '') {
            $entries[] = TextEntry::make("{$keyPrefix}_prompt_version")
                ->label('Версия промпта')
                ->state($promptVersion);
        }

        if ($dropped !== []) {
            $entries[] = TextEntry::make("{$keyPrefix}_dropped_notice")
                ->label('Отфильтровано неподтверждённых фраз')
                ->badge()
                ->color('gray')
                ->state(count($dropped).' (скрыты как неподтверждённые)');
        }

        $sentencesHtml = self::renderSentencesHtml($sentences, $record->document_version_id, $documentUrl, $sourceState);
        if ($sentencesHtml !== null) {
            $entries[] = TextEntry::make("{$keyPrefix}_sentences")
                ->label('Фразы обзора и доказательные фрагменты')
                ->html()
                ->state($sentencesHtml)
                ->columnSpanFull();
        }

        $claimsHtml = self::renderClaimsHtml($activeClaims, $record->document_version_id, $documentUrl, $sourceState);
        if ($claimsHtml !== null) {
            $entries[] = TextEntry::make("{$keyPrefix}_claims")
                ->label('Утверждения и параметры')
                ->html()
                ->state($claimsHtml)
                ->columnSpanFull();
        }

        $gapsHtml = self::renderGapsHtml($coverage, $withdrawn);
        if ($gapsHtml !== null) {
            $entries[] = TextEntry::make("{$keyPrefix}_gaps_detail")
                ->label('Пробелы и отозванные утверждения')
                ->html()
                ->state($gapsHtml)
                ->columnSpanFull();
        }

        return Section::make($title)
            ->compact()
            ->collapsible()
            ->columns(3)
            ->schema($entries);
    }

    /**
     * @param  array<array-key, mixed>  $sentences
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function renderSentencesHtml(
        array $sentences,
        int $expectedVersionId,
        ?string $documentUrl,
        array $sourceState,
    ): ?HtmlString {
        $items = [];
        foreach ($sentences as $sentence) {
            if (! is_array($sentence)) {
                continue;
            }
            $text = is_string($sentence['text'] ?? null) ? trim($sentence['text']) : '';
            if ($text === '') {
                continue;
            }

            $supplyBadge = ($sentence['supply_by_contractor'] ?? false) === true
                ? ' <span class="text-xs font-medium text-primary-600">[Поставка подрядчиком]</span>'
                : '';

            $targets = is_array($sentence['targets'] ?? null) ? $sentence['targets'] : [];
            $targetHtmlParts = [];
            foreach ($targets as $target) {
                if (! is_array($target)) {
                    continue;
                }
                $rendered = self::renderTargetBadge($target, $expectedVersionId, $documentUrl, $sourceState);
                if ($rendered !== null) {
                    $targetHtmlParts[] = $rendered;
                }
            }

            $evidenceBlock = $targetHtmlParts !== []
                ? '<div class="mt-1 space-y-1 text-xs text-gray-600">'.implode('', $targetHtmlParts).'</div>'
                : '<div class="mt-1 text-xs text-amber-600">Доказательная ссылка недоступна для текущей версии документа.</div>';

            $items[] = '<li class="py-1">'
                .'<div>'.e($text).$supplyBadge.'</div>'
                .$evidenceBlock
                .'</li>';
        }

        if ($items === []) {
            return null;
        }

        return new HtmlString('<ul class="list-disc pl-5 space-y-2">'.implode('', $items).'</ul>');
    }

    /**
     * @param  array<array-key, mixed>  $claims
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function renderClaimsHtml(
        array $claims,
        int $expectedVersionId,
        ?string $documentUrl,
        array $sourceState,
    ): ?HtmlString {
        $rows = [];
        foreach ($claims as $claim) {
            if (! is_array($claim)) {
                continue;
            }
            $id = is_string($claim['id'] ?? null) ? $claim['id'] : '—';
            $valueKind = is_string($claim['value_kind'] ?? null) ? $claim['value_kind'] : '';
            $itemName = is_string($claim['name'] ?? null) && trim($claim['name']) !== ''
                ? trim($claim['name'])
                : (is_string($claim['item'] ?? null) ? $claim['item'] : '—');
            $role = self::roleLabel(is_string($claim['role'] ?? null) ? $claim['role'] : null);
            $actor = self::actorLabel(is_string($claim['actor'] ?? null) ? $claim['actor'] : null);
            $nullReasonRaw = is_string($claim['null_reason'] ?? null) ? $claim['null_reason'] : null;
            $nullReasonLabel = $nullReasonRaw !== null ? (NullReason::tryFrom($nullReasonRaw)?->label() ?? $nullReasonRaw) : null;

            $valueText = self::formatClaimValue($claim, $valueKind);
            $siHint = self::formatSiHint($claim);

            $evidenceParts = [];
            $evidenceList = is_array($claim['evidence'] ?? null) ? $claim['evidence'] : [];
            foreach ($evidenceList as $ev) {
                if (! is_array($ev)) {
                    continue;
                }
                $locator = is_array($ev['locator'] ?? null) ? $ev['locator'] : [];
                $mergedTarget = [
                    'document_version_id' => $locator['document_version_id'] ?? null,
                    'fragment_id' => $ev['fragment_id'] ?? ($locator['fragment_id'] ?? null),
                    'navigation_type' => $locator['navigation_type'] ?? null,
                    'page' => $locator['page'] ?? null,
                    'block_index' => $locator['block_index'] ?? null,
                    'heading' => $locator['heading'] ?? null,
                    'quote' => $ev['quote'] ?? null,
                ];
                $rendered = self::renderTargetBadge($mergedTarget, $expectedVersionId, $documentUrl, $sourceState);
                if ($rendered !== null) {
                    $evidenceParts[] = $rendered;
                }
            }

            $metaParts = [];
            if ($role !== null) {
                $metaParts[] = 'Обязательность: '.e($role);
            }
            if ($actor !== null) {
                $metaParts[] = 'Сторона: '.e($actor);
            }
            if ($nullReasonLabel !== null) {
                $metaParts[] = 'Причина пропуска: '.e($nullReasonLabel);
            }
            if ($siHint !== null) {
                $metaParts[] = 'SI: '.e($siHint);
            }

            $rows[] = '<li class="py-1">'
                .'<div><strong>'.e($itemName).'</strong> '
                .'<span class="text-xs text-gray-500">('.e($id).')</span> — '
                .e($valueText).'</div>'
                .($metaParts !== [] ? '<div class="text-xs text-gray-600">'.implode(' · ', $metaParts).'</div>' : '')
                .($evidenceParts !== [] ? '<div class="mt-1 space-y-1 text-xs text-gray-600">'.implode('', $evidenceParts).'</div>' : '')
                .'</li>';
        }

        if ($rows === []) {
            return null;
        }

        return new HtmlString('<ul class="list-disc pl-5 space-y-2">'.implode('', $rows).'</ul>');
    }

    /**
     * @param  array<array-key, mixed>  $target
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function renderTargetBadge(
        array $target,
        int $expectedVersionId,
        ?string $documentUrl,
        array $sourceState,
    ): ?string {
        $targetVersionId = $target['document_version_id'] ?? null;
        if (is_int($targetVersionId) && $targetVersionId !== $expectedVersionId) {
            return null;
        }

        $fragmentId = is_string($target['fragment_id'] ?? null) ? trim($target['fragment_id']) : '';
        $navType = is_string($target['navigation_type'] ?? null) ? $target['navigation_type'] : '';
        $page = is_int($target['page'] ?? null) && $target['page'] > 0 ? $target['page'] : null;
        $blockIndex = is_int($target['block_index'] ?? null) && $target['block_index'] > 0 ? $target['block_index'] : null;
        $heading = is_string($target['heading'] ?? null) && trim($target['heading']) !== '' ? trim($target['heading']) : null;
        $quote = is_string($target['quote'] ?? null) && trim($target['quote']) !== '' ? trim($target['quote']) : null;

        $coordParts = [];
        if ($navType === 'verified_original_page' && $page !== null && ! $sourceState['original_evicted']) {
            $coordParts[] = 'стр. '.$page;
        } elseif ($blockIndex !== null) {
            $coordParts[] = 'блок '.$blockIndex;
        } elseif ($page !== null) {
            $coordParts[] = 'стр. '.$page.' (сохранённый фрагмент)';
        }

        if ($heading !== null) {
            $coordParts[] = $heading;
        }
        if ($fragmentId !== '') {
            $coordParts[] = '#'.$fragmentId;
        }

        $label = $coordParts !== [] ? implode(', ', $coordParts) : 'Фрагмент источника';

        $anchor = $fragmentId !== '' ? '#fragment-'.rawurlencode($fragmentId) : '';
        if ($documentUrl !== null) {
            $locationHtml = '<a href="'.e($documentUrl.$anchor).'" class="text-primary-600 underline">'
                .e($label)
                .'</a>';
        } else {
            $locationHtml = '<span class="font-medium">'.e($label).'</span>';
        }

        $quoteHtml = $quote !== null
            ? ' — <span class="italic">«'.e($quote).'»</span>'
            : '';

        return '<div>Основание: '.$locationHtml.$quoteHtml.'</div>';
    }

    /**
     * @param  array<array-key, mixed>  $coverage
     * @param  array<array-key, mixed>  $withdrawn
     */
    private static function renderGapsHtml(array $coverage, array $withdrawn): ?HtmlString
    {
        $lines = [];

        $missing = is_array($coverage['missing'] ?? null) ? $coverage['missing'] : [];
        if ($missing !== []) {
            $formattedMissing = array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $missing);
            $formattedMissing = array_values(array_filter($formattedMissing, static fn (string $v): bool => $v !== ''));
            if ($formattedMissing !== []) {
                $lines[] = '<li>Пропущенные участки охвата: '.e(implode(', ', $formattedMissing)).'</li>';
            }
        }

        foreach ($withdrawn as $item) {
            if (! is_array($item)) {
                continue;
            }
            $claimId = is_string($item['claim_id'] ?? null) ? $item['claim_id'] : '—';
            $reason = is_string($item['reason'] ?? null) ? $item['reason'] : 'unknown';
            $fragment = is_string($item['fragment_id'] ?? null) ? ' ('.e($item['fragment_id']).')' : '';
            $lines[] = '<li>Отозвано утверждение <strong>'.e($claimId).'</strong>'.$fragment.': '.e($reason).'</li>';
        }

        if ($lines === []) {
            return null;
        }

        return new HtmlString('<ul class="list-disc pl-5 space-y-1">'.implode('', $lines).'</ul>');
    }

    /**
     * @param  list<array<string, mixed>>  $dbSections
     * @param  list<array{role: string, schema: string, status: string, claims_count: int, issues_count: int}>  $summary
     */
    private static function renderSectionsSummaryHtml(array $dbSections, array $summary): ?HtmlString
    {
        $items = [];
        if ($dbSections !== []) {
            foreach ($dbSections as $sec) {
                $role = $sec['role'] instanceof SectionRoleCode ? $sec['role']->label() : 'Секция';
                $status = $sec['status'] instanceof SectionStatusCode ? $sec['status']->label() : '';
                $schema = is_string($sec['section_schema'] ?? null) ? $sec['section_schema'] : '';
                $claims = is_int($sec['claims_count'] ?? null) ? $sec['claims_count'] : 0;
                $issues = is_int($sec['issues_count'] ?? null) ? $sec['issues_count'] : 0;
                $nullReason = $sec['null_reason'] instanceof NullReason ? ' · причина: '.$sec['null_reason']->label() : '';
                $items[] = '<li><strong>'.e($role).'</strong> ('.e($schema).') — '.e($status)
                    .', утверждений: '.e((string) $claims).', вопросов: '.e((string) $issues).e($nullReason).'</li>';
            }
        } else {
            foreach ($summary as $entry) {
                $role = self::tryRoleFromKey($entry['role'])->label();
                $status = self::tryStatusFromKey($entry['status'])->label();
                $items[] = '<li><strong>'.e($role).'</strong> ('.e($entry['schema']).') — '.e($status)
                    .', утверждений: '.e((string) $entry['claims_count']).', вопросов: '.e((string) $entry['issues_count']).'</li>';
            }
        }

        if ($items === []) {
            return null;
        }

        return new HtmlString('<ul class="list-disc pl-5 space-y-1">'.implode('', $items).'</ul>');
    }

    /**
     * @param  array{original_evicted: bool, original_available: bool, representation_available: bool, representation_evicted: bool, representation_kind: ?string, representation_id: ?int}  $sourceState
     */
    private static function sourceFallbackNotice(array $sourceState): ?string
    {
        if (! $sourceState['original_evicted'] && ! $sourceState['representation_evicted']) {
            return null;
        }

        $kindLabel = self::representationKindLabel($sourceState['representation_kind']);

        if ($sourceState['original_evicted'] && $sourceState['representation_available']) {
            return sprintf(
                'Исходный файл удалён политикой хранения; используется проверенное представление (%s) и сохранённые фрагменты.',
                $kindLabel,
            );
        }

        if ($sourceState['original_evicted']) {
            return 'Исходный файл и рабочее представление удалены политикой хранения; показан сохранённый проверенный фрагмент.';
        }

        return 'Рабочее представление удалено политикой хранения; показан сохранённый проверенный фрагмент.';
    }

    private static function authorizedDocumentUrl(Analysis $record): ?string
    {
        $document = $record->documentVersion?->document;
        $user = Auth::user();

        if ($document === null
            || ! $user instanceof User
            || ! $user->hasPermission(DocumentPermission::View)
            || ! DocumentResource::canViewAny()
            || ! DocumentResource::getAuthorizationResponse('view')->allowed()
            || ! app(DocumentActionRepository::class)->inCatalog($document->id)) {
            return null;
        }

        return DocumentResource::getUrl('view', ['record' => $document]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private static function extractRepresentationId(?array $payload): ?int
    {
        if ($payload === null) {
            return null;
        }

        $sections = self::extractPayloadSections($payload);
        foreach ($sections as $section) {
            $span = is_array($section['fragment_span'] ?? null) ? $section['fragment_span'] : [];
            if (is_int($span['representation_id'] ?? null) && $span['representation_id'] > 0) {
                return $span['representation_id'];
            }
            $inner = is_array($section['payload'] ?? null) ? $section['payload'] : [];
            if (is_int($inner['representation_id'] ?? null) && $inner['representation_id'] > 0) {
                return $inner['representation_id'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return list<array<string, mixed>>
     */
    private static function extractPayloadSections(?array $payload): array
    {
        $rawSections = $payload['sections'] ?? null;
        if ($payload === null || ! is_array($rawSections)) {
            return [];
        }

        $result = [];
        foreach ($rawSections as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $section
     */
    private static function payloadSectionMatchKey(array $section): string
    {
        $role = is_string($section['role'] ?? null) ? $section['role'] : '';
        $schema = is_string($section['schema'] ?? null) ? $section['schema'] : '';
        $rawSpanHash = $section['span_hash'] ?? null;
        if (is_string($rawSpanHash) && preg_match('/^[0-9a-fA-F]{64}$/D', $rawSpanHash) === 1) {
            $spanHash = strtolower($rawSpanHash);
        } else {
            $fragmentSpan = is_array($section['fragment_span'] ?? null) ? $section['fragment_span'] : [];
            $fragmentSpanJson = CanonicalJson::encode($fragmentSpan === [] ? (object) [] : $fragmentSpan);
            $spanHash = ContentHash::of($fragmentSpanJson)->hex;
        }

        return $role."\0".$schema."\0".$spanHash;
    }

    /**
     * @param  array<array-key, mixed>  $coverage
     */
    private static function formatCoverageSummary(array $coverage): string
    {
        if ($coverage === []) {
            return 'Нет данных об охвате';
        }

        $basis = is_string($coverage['basis'] ?? null) ? $coverage['basis'] : 'block';
        $total = is_int($coverage['total'] ?? null) ? $coverage['total'] : null;
        $covered = is_array($coverage['covered'] ?? null) ? count($coverage['covered']) : null;
        $missing = is_array($coverage['missing'] ?? null) ? count($coverage['missing']) : 0;

        $unitLabel = match ($basis) {
            'page' => 'стр.',
            'block' => 'блоков',
            default => $basis,
        };

        $parts = [];
        if ($covered !== null && $total !== null) {
            $parts[] = "покрыто {$covered} из {$total} ({$unitLabel})";
        } elseif ($covered !== null) {
            $parts[] = "покрыто {$covered} ({$unitLabel})";
        }

        if ($missing > 0) {
            $parts[] = "пропущено: {$missing}";
        } else {
            $parts[] = 'пропусков нет';
        }

        return implode(', ', $parts);
    }

    /**
     * @param  array<array-key, mixed>  $claim
     */
    private static function formatClaimValue(array $claim, string $valueKind): string
    {
        $unit = is_string($claim['unit_raw'] ?? null) ? trim($claim['unit_raw']) : '';
        $unitSuffix = $unit !== '' ? ' '.$unit : '';

        if ($valueKind === 'quantity') {
            $qty = is_string($claim['quantity'] ?? null) ? $claim['quantity'] : (is_string($claim['value'] ?? null) ? $claim['value'] : '—');

            return $qty.$unitSuffix;
        }

        $param = is_string($claim['parameter'] ?? null) ? $claim['parameter'].': ' : '';
        $op = is_string($claim['operator'] ?? null) ? $claim['operator'] : '';
        $val = is_string($claim['value'] ?? null) ? $claim['value'] : '—';
        $valMax = is_string($claim['value_max'] ?? null) ? $claim['value_max'] : null;

        $formatted = match ($op) {
            'gte' => 'не менее '.$val.$unitSuffix,
            'gt' => 'более '.$val.$unitSuffix,
            'lte' => 'не более '.$val.$unitSuffix,
            'lt' => 'менее '.$val.$unitSuffix,
            'between' => $valMax !== null ? "от {$val} до {$valMax}{$unitSuffix}" : "от {$val}{$unitSuffix}",
            'eq' => $val.$unitSuffix,
            default => $val.$unitSuffix,
        };

        return $param.$formatted;
    }

    /**
     * @param  array<array-key, mixed>  $claim
     */
    private static function formatSiHint(array $claim): ?string
    {
        $valueSi = is_string($claim['value_si'] ?? null) ? $claim['value_si'] : null;
        $baseUnit = is_string($claim['base_si_unit'] ?? null) ? $claim['base_si_unit'] : null;
        if ($valueSi === null || $baseUnit === null) {
            return null;
        }

        $valueMaxSi = is_string($claim['value_max_si'] ?? null) ? $claim['value_max_si'] : null;

        return $valueMaxSi !== null
            ? "{$valueSi}..{$valueMaxSi} {$baseUnit}"
            : "{$valueSi} {$baseUnit}";
    }

    private static function roleLabel(?string $role): ?string
    {
        return match ($role) {
            'required' => 'Обязательно',
            'example' => 'Пример',
            'offer' => 'Предложение',
            'context' => 'Контекст',
            'uncertain' => 'Неопределённо',
            default => $role,
        };
    }

    private static function actorLabel(?string $actor): ?string
    {
        return match ($actor) {
            'contractor' => 'Подрядчик',
            'customer' => 'Заказчик',
            'other', 'third_party' => 'Иная сторона',
            'unknown' => 'Не указана',
            default => $actor,
        };
    }

    private static function representationKindLabel(?string $kind): string
    {
        return match ($kind) {
            RepresentationKind::Text->value => 'текстовое представление',
            RepresentationKind::TextGrid->value => 'табличная сетка',
            RepresentationKind::Pdf->value => 'PDF-представление',
            RepresentationKind::PdfOcr->value => 'PDF с OCR-слоем',
            RepresentationKind::StructuredXml->value => 'структурированный XML',
            RepresentationKind::PdfAlt->value => 'альтернативный PDF',
            default => $kind !== null && $kind !== '' ? $kind : 'проверенное представление',
        };
    }

    private static function tryRoleFromKey(string $key): SectionRoleCode
    {
        try {
            return SectionRoleCode::fromKey($key);
        } catch (\InvalidArgumentException) {
            return SectionRoleCode::Other;
        }
    }

    private static function tryStatusFromKey(string $key): SectionStatusCode
    {
        try {
            return SectionStatusCode::fromKey($key);
        } catch (\InvalidArgumentException) {
            return SectionStatusCode::Accepted;
        }
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, string>>
     */
    private static function normalizeLegacyMapList(mixed $rawList, array $keys): array
    {
        if (! is_array($rawList)) {
            return [];
        }

        $normalized = [];
        foreach ($rawList as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $row = [];
            foreach ($keys as $key) {
                $val = $entry[$key] ?? null;
                $row[$key] = is_string($val) ? trim($val) : '';
            }
            $normalized[] = $row;
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private static function normalizeStringList(mixed $rawList): array
    {
        if (! is_array($rawList)) {
            return [];
        }

        $result = [];
        foreach ($rawList as $item) {
            if (is_string($item) && trim($item) !== '') {
                $result[] = trim($item);
            }
        }

        return $result;
    }

    /**
     * @param  list<array<string, string>>  $items
     * @param  callable(array<string, string>): string  $formatter
     */
    private static function renderLegacyListHtml(array $items, callable $formatter): HtmlString
    {
        $li = array_map(static fn (array $item): string => '<li>'.$formatter($item).'</li>', $items);

        return new HtmlString('<ul class="list-disc pl-5 space-y-1">'.implode('', $li).'</ul>');
    }

    /**
     * @param  list<string>  $items
     */
    private static function renderPlainBulletsHtml(array $items): HtmlString
    {
        $li = array_map(static fn (string $item): string => '<li>'.e($item).'</li>', $items);

        return new HtmlString('<ul class="list-disc pl-5 space-y-1">'.implode('', $li).'</ul>');
    }
}
