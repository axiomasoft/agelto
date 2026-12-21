<?php

declare(strict_types=1);

use App\Actions\Procurement\Ai\ReviewAnalysisAction;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\NullReason;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Filament\Resources\Procurement\Documents\DocumentResource;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Intelligence\Search\IntelArchiveTakedownService;
use App\Services\Procurement\Intelligence\Storage\IntelPartitionManager;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\RefreshesIntelDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshesIntelDatabase::class);

function techSpecOperator(): User
{
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);

    return $user;
}

function techSpecAnalysisReaderWithoutDocumentView(): User
{
    $user = User::factory()->create();
    $user->grantPermission(AnalysisPermission::ViewAny);
    $user->grantPermission(AnalysisPermission::View);
    $user->grantPermission(DocumentPermission::ViewAny);

    return $user;
}

/**
 * Создаёт документ в публичной закупке, версию, текстовое представление, активный синтез в `agelto_intel`
 * и квитанцию `intel-pointer/1` в `prc_ai_analyses`.
 *
 * @param  array<string, mixed>  $reviewOverrides
 * @return array{
 *     analysis: Analysis,
 *     document: Document,
 *     version: DocumentVersion,
 *     representation: DocumentRepresentation,
 *     pointer: IntelPointerProjection,
 *     epoch_month: string
 * }
 */
function createIntelTechSpecAnalysis(
    array $reviewOverrides = [],
    bool $forceExternalPayload = false,
    bool $withExtraEmptySection = false,
): array {
    $epochMonth = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
    app(IntelPartitionManager::class)->ensure(CarbonImmutable::parse($epochMonth, 'UTC'));

    $procurement = Procurement::factory()->create();
    $platformId = $procurement->platform_id;
    $document = Document::factory()->create([
        'platform_id' => $platformId,
        'procurement_id' => $procurement->id,
        'title' => 'ТЗ на поставку насосов НС-1.pdf',
        'source_url' => 'https://procurement.example.test/files/tz-ns1.pdf',
    ]);
    $version = DocumentVersion::factory()->create([
        'document_id' => $document->id,
    ]);
    $document->forceFill(['current_version_id' => $version->id])->save();

    $representation = DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id,
        'kind' => RepresentationKind::Text,
        'mime' => 'text/plain',
    ]);

    $otherVersionId = $version->id + 999999;

    $reviewPayload = array_replace_recursive([
        'schema' => TechSpecReview::SCHEMA_VERSION,
        'subject' => [
            'subject_kind' => 'procurement',
            'subject_id' => $procurement->id,
            'tenant_id' => null,
        ],
        'document_version_id' => $version->id,
        'representation_id' => $representation->id,
        'content_hash' => $representation->content_hash,
        'summary_text' => '4 насоса НС-1, каждый от 40 м³/ч, поставляет подрядчик <script>alert("xss")</script>',
        'sentences' => [
            [
                'text' => 'Подрядчик поставляет 4 насоса НС-1 с подачей от 40 м³/ч <img src=x onerror=alert(1)>',
                'claim_ids' => ['c1', 'c2'],
                'supply_by_contractor' => true,
                'synthesized' => true,
                'targets' => [
                    [
                        'subject' => ['subject_kind' => 'procurement', 'subject_id' => $procurement->id, 'tenant_id' => null],
                        'document_version_id' => $version->id,
                        'representation_id' => $representation->id,
                        'fragment_id' => 'p4-7',
                        'navigation_type' => 'verified_original_page',
                        'page' => 4,
                        'block_index' => 7,
                        'heading' => 'п. 7 Оборудование <b>НС-1</b>',
                        'quote' => 'Подрядчик поставляет для НС-1 4 насоса <script>bad()</script>.',
                        'char_start' => 0,
                        'char_end' => 60,
                    ],
                    [
                        'subject' => ['subject_kind' => 'procurement', 'subject_id' => $procurement->id, 'tenant_id' => null],
                        'document_version_id' => $version->id,
                        'representation_id' => $representation->id,
                        'fragment_id' => 'b2-1',
                        'navigation_type' => 'representation_block',
                        'block_index' => 2,
                        'heading' => 'Приложение 1',
                        'quote' => 'Подача каждого не менее 40 м³/ч.',
                        'char_start' => 61,
                        'char_end' => 95,
                    ],
                    // Чужая версия документа — должна быть скрыта при рендере!
                    [
                        'subject' => ['subject_kind' => 'procurement', 'subject_id' => $procurement->id, 'tenant_id' => null],
                        'document_version_id' => $otherVersionId,
                        'representation_id' => $representation->id,
                        'fragment_id' => 'foreign-99',
                        'navigation_type' => 'verified_original_page',
                        'page' => 99,
                        'block_index' => 99,
                        'heading' => 'ЧУЖАЯ ВЕРСИЯ',
                        'quote' => 'Скрытая цитата чужой версии',
                        'char_start' => 0,
                        'char_end' => 20,
                    ],
                ],
            ],
        ],
        'targets' => [],
        'active_claims' => [
            [
                'id' => 'c1',
                'composite_key' => 'v1:p4-7:c1',
                'value_kind' => 'quantity',
                'item' => 'n1',
                'parent_item' => null,
                'name' => 'Насос центробежный НС-1',
                'role' => 'required',
                'actor' => 'contractor',
                'quantity' => '4',
                'unit_raw' => 'шт',
                'canonical_unit_code' => '796',
                'unit_id' => 1,
                'dimension' => 'count',
                'base_si_unit' => 'pcs',
                'value_si' => '4',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    [
                        'fragment_id' => 'p4-7',
                        'quote' => 'Подрядчик поставляет для НС-1 4 насоса.',
                        'locator' => [
                            'document_version_id' => $version->id,
                            'representation_id' => $representation->id,
                            'navigation_type' => 'verified_original_page',
                            'page' => 4,
                            'block_index' => 7,
                        ],
                    ],
                ],
            ],
            [
                'id' => 'c2',
                'composite_key' => 'v1:p4-7:c2',
                'value_kind' => 'numeric_range',
                'item' => 'n1',
                'parent_item' => null,
                'parameter' => 'flow_rate_per_unit',
                'operator' => 'gte',
                'value' => '40',
                'value_max' => null,
                'unit_raw' => 'м³/ч',
                'canonical_unit_code' => '113',
                'unit_id' => 12,
                'dimension' => 'volume_flow',
                'base_si_unit' => 'm3/s',
                'value_si' => '0.011111',
                'value_max_si' => null,
                'provenance_tier' => 'text',
                'null_reason' => NullReason::NotStated->value,
                'evidence' => [
                    [
                        'fragment_id' => 'b2-1',
                        'quote' => 'Подача каждого не менее 40 м³/ч.',
                        'locator' => [
                            'document_version_id' => $version->id,
                            'representation_id' => $representation->id,
                            'navigation_type' => 'representation_block',
                            'block_index' => 2,
                        ],
                    ],
                ],
            ],
        ],
        'contractor_supply_claim_ids' => ['c1'],
        'withdrawn_claims' => [
            ['claim_id' => 'c9', 'reason' => 'page_deleted', 'fragment_id' => 'p5-1'],
        ],
        'dropped_phrases' => [
            ['text' => 'СЕКРЕТНАЯ_НЕПОДТВЕРЖДЁННАЯ_ПРОЗА', 'reason' => 'unsupported_claim', 'claim_ids' => ['c404']],
        ],
        'pii_state' => 'redacted',
        'redactor_version' => 1,
        'coverage' => [
            'basis' => 'page',
            'total' => 5,
            'covered' => [1, 2, 3, 4],
            'missing' => [5],
        ],
        'has_gaps' => true,
        'counts' => [
            'active_claims' => 2,
            'contractor_supply' => 1,
            'targets' => 2,
            'withdrawn_claims' => 1,
            'dropped_phrases' => 1,
            'sentences' => 1,
        ],
    ], $reviewOverrides);

    $sections = [
        [
            'role' => SectionRoleCode::TechSpec->key(),
            'fragment_span' => ['representation_id' => $representation->id, 'fragment_count' => 2],
            'schema' => TechSpecReview::SCHEMA_VERSION,
            'status' => SectionStatusCode::Accepted->key(),
            'null_reason' => null,
            'payload' => $reviewPayload,
            'prompt_version' => 'extraction:tech_spec_proposal_v2@1',
            'claims_count' => count($reviewPayload['active_claims']),
            'issues_count' => 1,
        ],
    ];

    if ($withExtraEmptySection) {
        $sections[] = [
            'role' => SectionRoleCode::Schedule->key(),
            'fragment_span' => ['representation_id' => $representation->id, 'fragment_count' => 1],
            'schema' => 'schedule/1',
            'status' => SectionStatusCode::Empty->key(),
            'null_reason' => NullReason::NotStated->value,
            'payload' => null,
            'prompt_version' => 'extraction:tech_spec_proposal_v2@1',
            'claims_count' => 0,
            'issues_count' => 0,
        ];
    }

    $envelope = new DocumentExtractionEnvelope(
        sections: $sections,
        coverage: $reviewPayload['coverage'],
        sourceObservedAt: '2026-06-15T10:00:00Z',
    );

    $runId = new ProcessUuid((string) Str::uuid7());
    $repo = app(IntelSynthesisRepository::class);
    $candidate = $repo->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $document->id,
        documentVersionId: $version->id,
        contentSha256: new ContentHash(hash('sha256', 'tz-content-'.$version->id)),
        analysisRunId: $runId,
        recipeHash: new ContentHash(hash('sha256', 'recipe-'.$version->id)),
        envelope: $envelope,
        piiState: PiiStateCode::Redacted,
        redactorVersion: 1,
        step: AnalysisStep::Extraction,
        forceExternalPayload: $forceExternalPayload,
    );

    $activated = $repo->activateSynthesis(
        epochMonth: $epochMonth,
        documentVersionId: $version->id,
        analysisRunId: $runId,
    );

    $pointer = IntelPointerProjection::fromSynthesis(
        synthesisId: $activated['synthesis_id'],
        epochMonth: $activated['epoch_month'],
        documentType: AiDocumentType::TechSpec,
        schemaVersion: $activated['schema_version'],
        sectionsSummary: $activated['sections_summary'],
        payloadSha256: $activated['payload_sha256'],
        payloadStorage: $activated['payload_storage'],
        payloadRef: $activated['payload_ref'],
        piiState: $activated['pii_state'],
    );

    $analysis = Analysis::factory()->create([
        'document_version_id' => $version->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => $pointer->toArray(),
    ]);

    return [
        'analysis' => $analysis,
        'document' => $document,
        'version' => $version,
        'representation' => $representation,
        'pointer' => $pointer,
        'epoch_month' => $epochMonth,
    ];
}

test('AC-1: проверенный обзор ТЗ из intel-pointer/1 отображается с фрагментами, экранированием HTML, скрытием чужих ссылок и проверкой DocumentPermission::View', function (): void {
    $fixture = createIntelTechSpecAnalysis(withExtraEmptySection: true);
    $analysis = $fixture['analysis'];
    $document = $fixture['document'];
    $documentUrl = DocumentResource::getUrl('view', ['record' => $document]);

    // 1. Оператор с DocumentPermission::View видит обзор, несколько оснований, null_reason, экранированный HTML и ссылки на документ.
    actingAs(techSpecOperator());

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Проверенный обзор документа (agelto_intel)')
        ->assertSee('Насос центробежный НС-1')
        ->assertSee('Поставка подрядчиком')
        ->assertSee('не менее 40 м³/ч')
        ->assertSee('Не указано в источнике')
        ->assertSee('стр. 4, п. 7 Оборудование')
        ->assertSee('блок 2, Приложение 1')
        ->assertSee('Есть пробелы охвата')
        ->assertSee('Отозвано утверждение')
        ->assertSeeHtml(e($documentUrl.'#fragment-p4-7'))
        ->assertSeeHtml(e($documentUrl.'#fragment-b2-1'))
        ->assertActionVisible('downloadDocument')
        // HTML экранирован (нет неэкранированного <script> или <img onerror=...>)
        ->assertDontSee('<script>alert("xss")</script>', escape: false)
        ->assertDontSee('<script>bad()</script>', escape: false)
        ->assertDontSee('<img src=x onerror=alert(1)>', escape: false)
        // Неподтверждённые фразы (dropped_phrases) скрыты
        ->assertDontSee('СЕКРЕТНАЯ_НЕПОДТВЕРЖДЁННАЯ_ПРОЗА')
        // Ссылка на чужую версию документа скрыта
        ->assertDontSee('ЧУЖАЯ ВЕРСИЯ')
        ->assertDontSee('Скрытая цитата чужой версии')
        ->assertDontSee('foreign-99');

    // 2. Пользователь с Analysis.View + Document.ViewAny, но БЕЗ DocumentPermission::View:
    // обзор и цитаты видны, но ссылка на карточку документа и кнопка скачивания скрыты.
    actingAs(techSpecAnalysisReaderWithoutDocumentView());

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Насос центробежный НС-1')
        ->assertSee('стр. 4, п. 7 Оборудование')
        ->assertDontSeeHtml($documentUrl)
        ->assertActionHidden('downloadDocument');
});

test('AC-1 негатив: отсутствующая запись в intel_document_syntheses, tenant_id != NULL и недоступная БД intel дают мягкий degraded-вид без 500', function (): void {
    $fixture = createIntelTechSpecAnalysis();
    $analysis = $fixture['analysis'];
    $document = $fixture['document'];
    $pointer = $fixture['pointer'];
    $documentUrl = DocumentResource::getUrl('view', ['record' => $document]);

    // 1. Удаляем запись из intel_document_syntheses -> degraded 'missing' без 500.
    DB::connection('intel')->delete(
        'DELETE FROM intel_document_syntheses WHERE epoch_month = ? AND id = ?',
        [$pointer->epochMonth, $pointer->synthesisId->value],
    );

    $loadedMissing = app(IntelSynthesisRepository::class)->loadForAnalysisView($pointer, $analysis->document_version_id);
    expect($loadedMissing['status'])->toBe('missing')
        ->and($loadedMissing['payload'])->toBeNull();

    actingAs(techSpecOperator());
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Ограниченный режим (без полного тела обзора)')
        ->assertSee($pointer->synthesisId->value)
        ->assertSeeHtml(e($documentUrl));

    // Без DocumentPermission::View ссылка на документ в degraded-виде тоже скрыта.
    actingAs(techSpecAnalysisReaderWithoutDocumentView());
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Ограниченный режим (без полного тела обзора)')
        ->assertDontSeeHtml($documentUrl);

    // 2. Недоступная БД intel (сломанное имя соединения) -> degraded 'unavailable' без 500.
    app()->instance(
        IntelSynthesisRepository::class,
        new IntelSynthesisRepository(connection: 'nonexistent_intel_connection'),
    );

    $loadedUnavailable = app(IntelSynthesisRepository::class)->loadForAnalysisView($pointer, $analysis->document_version_id);
    expect($loadedUnavailable['status'])->toBe('unavailable')
        ->and($loadedUnavailable['payload'])->toBeNull();

    actingAs(techSpecOperator());
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Ограниченный режим (без полного тела обзора)')
        ->assertSee('временно недоступно')
        ->assertSeeHtml(e($documentUrl));
});

test('AC-1 негатив: удалённый S3 payload и удалённый GC исходник/представление работают через fallback без 500', function (): void {
    Storage::fake('intel_s3');
    config()->set('intel.payload.storage', 'hybrid_s3');
    config()->set('intel.payload.disk', 'intel_s3');
    config()->set('intel.payload.inline_max_bytes', 64);

    $fixture = createIntelTechSpecAnalysis(forceExternalPayload: true);
    $analysis = $fixture['analysis'];
    $version = $fixture['version'];
    $representation = $fixture['representation'];
    $pointer = $fixture['pointer'];

    expect($pointer->payloadStorage)->toBe(PayloadStorageCode::S3)
        ->and($pointer->payloadRef)->not->toBeNull();

    // 1. Помечаем исходник как удалённый GC (blob evicted) при живом текстовом представлении -> fallback-уведомление и сохранение обзора.
    expect($version->blob_id)->not->toBeNull()
        ->and($representation->blob_id)->not->toBeNull();

    DB::table('prc_document_blobs')->where('id', $version->blob_id)->update([
        'deletion_marked_at' => now()->subHour(),
        'evicted_at' => now()->subMinutes(10),
    ]);

    actingAs(techSpecOperator());
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Исходный файл удалён политикой хранения; используется проверенное представление (текстовое представление)')
        ->assertSee('Насос центробежный НС-1');

    // 2. Помечаем также представление как удалённое GC -> fallback на сохранённый фрагмент без 500.
    DB::table('prc_document_blobs')->where('id', $representation->blob_id)->update([
        'deletion_marked_at' => now()->subHour(),
        'evicted_at' => now()->subMinutes(5),
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Исходный файл и рабочее представление удалены политикой хранения; показан сохранённый проверенный фрагмент.')
        ->assertSee('Подрядчик поставляет для НС-1 4 насоса');

    // 3. Удаляем сам S3 payload -> degraded 'payload_unavailable' со сводкой секций без 500.
    Storage::disk('intel_s3')->delete((string) $pointer->payloadRef);

    $loadedPayloadMissing = app(IntelSynthesisRepository::class)->loadForAnalysisView($pointer, $version->id);
    expect($loadedPayloadMissing['status'])->toBe('payload_unavailable')
        ->and($loadedPayloadMissing['sections'])->toHaveCount(1);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Ограниченный режим (без полного тела обзора)')
        ->assertSee('Полный текст обзора недоступен в хранилище')
        ->assertSee('Техническое задание');
});

test('AC-2: legacy tech_spec_summary/1 помечен ограниченной доказательностью, а битый JSON сохраняет точное сообщение unreadableResult()', function (): void {
    actingAs(techSpecOperator());

    // 1. Legacy tech_spec_summary/1
    $legacy = Analysis::factory()->create([
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => [
            'schema_version' => 'tech_spec_summary/1',
            'document_type' => 'tech_spec',
            'object_name' => 'Насосная станция НС-1',
            'executive_summary' => 'Поставка насосов <script>alert("legacy")</script>',
            'key_requirements' => [
                ['category' => 'Оборудование', 'text' => 'Подача >= 40 м³/ч', 'source_location' => 'стр. 4'],
            ],
            'risks' => [
                ['severity' => 'high', 'description' => 'Не указан срок поставки', 'source_location' => null],
            ],
        ],
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $legacy->id])
        ->assertSuccessful()
        ->assertSee('Ограниченная доказательность (устаревший формат tech_spec_summary/1)')
        ->assertSee('Насосная станция НС-1')
        ->assertSee('Подача >= 40 м³/ч')
        ->assertDontSee('<script>alert("legacy")</script>', escape: false);

    // 2. Повреждённый JSON в extraction (и битый intel-pointer/1) -> прежняя точная фраза из AnalysisResourceTest:250-264
    $broken = Analysis::factory()->create([
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => [
            'schema' => 'intel-pointer/1',
            'synthesis_id' => 'not-a-uuid',
        ],
    ]);

    Livewire::test(ViewAnalysis::class, ['record' => $broken->id])
        ->assertSuccessful()
        ->assertSee('Результат сохранён в неподдерживаемом или повреждённом формате.')
        ->callAction(TestAction::make('downloadOriginalResult')->schemaComponent('result_unreadable'))
        ->assertFileDownloaded("analysis-{$broken->id}-result.json");
});

test('AC-2: разделённые действия SourceError / UnitError / WrongProduct сохраняют версию, не нарушают prc_ai_accepted_result_immutable и не создают gold или общий синоним', function (): void {
    $operator = techSpecOperator();
    actingAs($operator);

    $fixture = createIntelTechSpecAnalysis();
    $analysis = $fixture['analysis']->refresh();
    $originalResult = $analysis->result?->all();
    $pointer = $fixture['pointer'];

    // 1. Вызов разделённых действий на ViewAnalysis (SourceError, UnitError, WrongProduct)
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->callAction('reportSourceError', [
            'field_path' => 'p4-7',
            'content' => 'В оригинале указан другой пункт',
        ])
        ->assertNotified('Замечание «Ошибка источника» сохранено')
        ->callAction('reportUnitError', [
            'field_path' => '$.sections[tech_spec].claims[c2]',
            'content' => 'Неверная единица м³/ч вместо л/с',
        ])
        ->assertNotified('Замечание «Ошибка единицы измерения» сохранено')
        ->callAction('reportWrongProduct', [
            'field_path' => '$.sections[tech_spec].claims[c1]',
            'content' => 'Это задвижка, а не насос',
        ])
        ->assertNotified('Замечание «Не тот товар» сохранено');

    // 2. Даже при попытке передать is_reusable=true через rejectWithCorrection для UnitError синоним НЕ создаётся (is_reusable=false).
    $savedDirect = app(ReviewAnalysisAction::class)->rejectWithCorrection(
        analysisId: $analysis->id,
        reviewerId: $operator->id,
        correction: [
            'field_path' => 'c2',
            'reason' => CorrectionReason::UnitError->value,
            'content' => 'Проверка запрета синонима одним кликом',
            'is_reusable' => true,
        ],
    );
    expect($savedDirect)->toBeTrue();

    $corrections = Correction::query()
        ->where('analysis_id', $analysis->id)
        ->orderBy('id')
        ->get();

    expect($corrections)->toHaveCount(4)
        ->and($corrections->pluck('reason')->all())->toBe([
            CorrectionReason::SourceError,
            CorrectionReason::UnitError,
            CorrectionReason::WrongProduct,
            CorrectionReason::UnitError,
        ]);

    foreach ($corrections as $correction) {
        expect($correction->is_reusable)->toBeFalse()
            ->and($correction->hint)->toContain('analysis#'.$analysis->id)
            ->and($correction->hint)->toContain('schema=intel-pointer/1')
            ->and($correction->hint)->toContain('synthesis='.$pointer->synthesisId->value);
    }

    // Принятый result неизменен, gold не создан (0 записей).
    $analysis->refresh();
    expect($analysis->result?->all())->toBe($originalResult)
        ->and($analysis->review_status)->toBe(ReviewStatus::Rejected)
        ->and(DatasetExample::query()->where('analysis_id', $analysis->id)->count())->toBe(0);

    // Прямое подтверждение ТЗ также не создаёт сметный gold.
    expect(app(ReviewAnalysisAction::class)->approve($analysis->id, $operator->id, rejectSuperseded: true))->toBeTrue()
        ->and(app(ReviewAnalysisAction::class)->approve($analysis->id, $operator->id, rejectSuperseded: true))->toBeFalse()
        ->and(DatasetExample::query()->where('analysis_id', $analysis->id)->count())->toBe(0);

    // Проверяем, что триггер prc_ai_accepted_result_immutable активен и защищает result от изменения.
    expect(fn () => DB::update(
        "UPDATE prc_ai_analyses SET result = '{}'::jsonb WHERE id = ?",
        [$analysis->id],
    ))->toThrow(QueryException::class, 'Accepted analysis result is immutable');
});

test('AC-2 негатив и гонка: подтверждение или правка устаревшей (superseded_at IS NOT NULL) версии анализа отклоняются без перетирания нового результата', function (): void {
    $operator = techSpecOperator();
    actingAs($operator);

    $fixture = createIntelTechSpecAnalysis();
    $oldAnalysis = $fixture['analysis'];
    $version = $fixture['version'];

    // Открываем страницу пока старый анализ ещё активен.
    $page = Livewire::test(ViewAnalysis::class, ['record' => $oldAnalysis->id])
        ->assertSuccessful()
        ->assertActionVisible('approve')
        ->assertActionVisible('rejectWithCorrection');

    // В середине ревью выходит новая активная версия анализа — старая становится superseded.
    DB::table('prc_ai_analyses')->where('id', $oldAnalysis->id)->update(['superseded_at' => now()]);
    $newAnalysis = Analysis::factory()->create([
        'document_version_id' => $version->id,
        'parent_analysis_id' => $oldAnalysis->id,
        'step' => AnalysisStep::Extraction,
        'status' => AnalysisStatus::Succeeded,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => $fixture['pointer']->toArray(),
    ]);

    // Попытка подтвердить или внести правку в устаревшую версию через Action и через Livewire -> отказ.
    $review = app(ReviewAnalysisAction::class);
    expect($review->approve($oldAnalysis->id, $operator->id))->toBeFalse()
        ->and($review->approve($oldAnalysis->id, $operator->id, rejectSuperseded: true))->toBeFalse()
        ->and($review->rejectWithCorrection($oldAnalysis->id, $operator->id, [
            'reason' => CorrectionReason::SourceError->value,
            'content' => 'Попытка правки устаревшей версии',
        ]))->toBeFalse();

    // Попытка выполнить уже открытый экшен на странице (обход клиентской видимости) не должна применить решение.
    $page->call('mountAction', 'approve')->call('callMountedAction')
        ->call('mountAction', 'rejectWithCorrection')->call('callMountedAction');

    // Старый анализ остался unreviewed без коррекций; новый активный анализ не затронут.
    expect($oldAnalysis->refresh()->review_status)->toBe(ReviewStatus::Unreviewed)
        ->and(Correction::query()->where('analysis_id', $oldAnalysis->id)->count())->toBe(0)
        ->and($newAnalysis->refresh()->review_status)->toBe(ReviewStatus::Unreviewed)
        ->and($newAnalysis->superseded_at)->toBeNull();

    // При повторном открытии карточки устаревшего анализа действия ревью скрыты.
    Livewire::test(ViewAnalysis::class, ['record' => $oldAnalysis->id])
        ->assertSuccessful()
        ->assertActionHidden('approve')
        ->assertActionHidden('rejectWithCorrection')
        ->assertActionHidden('reportSourceError');
});

test('AC-3: 152-ФЗ отзыв через IntelArchiveTakedownService немедленно переводит обзор ТЗ в статус отзыва, скрывает текст и удаляет S3 payload', function (): void {
    Storage::fake('intel_s3');
    config()->set('intel.payload.storage', 'hybrid_s3');
    config()->set('intel.payload.disk', 'intel_s3');
    config()->set('intel.payload.inline_max_bytes', 64);

    $fixture = createIntelTechSpecAnalysis(forceExternalPayload: true);
    $analysis = $fixture['analysis'];
    $document = $fixture['document'];
    $pointer = $fixture['pointer'];

    expect($pointer->payloadStorage)->toBe(PayloadStorageCode::S3)
        ->and($pointer->payloadRef)->not->toBeNull()
        ->and(Storage::disk('intel_s3')->exists((string) $pointer->payloadRef))->toBeTrue();

    actingAs(techSpecOperator());

    // До отзыва обзор полностью виден.
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Проверенный обзор документа (agelto_intel)')
        ->assertSee('Насос центробежный НС-1');

    // Выполняем 152-ФЗ отзыв.
    $takedown = app(IntelArchiveTakedownService::class)->takedownProcurement(
        procurementId: (int) $document->procurement_id,
        reason: '152-ФЗ: отзыв по требованию субъекта',
    );
    expect($takedown['takedown_recorded'])->toBeTrue()
        ->and($takedown['s3_objects_deleted'])->toBe(1)
        ->and(Storage::disk('intel_s3')->missing((string) $pointer->payloadRef))->toBeTrue();

    // После отзыва карточка открывается без 500, показывает статус отзыва и скрывает отозванный контент.
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Ограниченный режим (без полного тела обзора)')
        ->assertSee('отозвана по 152-ФЗ')
        ->assertDontSee('Насос центробежный НС-1')
        ->assertDontSee('Подрядчик поставляет для НС-1 4 насоса');
});

test('AC-3: статус актуальности и ограниченные права на просмотре обзора ТЗ (без Analysis.View, без Edit/Document.View, скрытая площадка)', function (): void {
    $fixture = createIntelTechSpecAnalysis();
    $analysis = $fixture['analysis'];
    $document = $fixture['document'];
    $documentUrl = DocumentResource::getUrl('view', ['record' => $document]);

    // 1. Пользователь без AnalysisPermission::View получает 403/404 (запись скрыта AzGuard) без утечки текста.
    $noAccessUser = User::factory()->create();
    actingAs($noAccessUser);
    $noAccessResponse = get(AnalysisResource::getUrl('view', ['record' => $analysis]));
    expect($noAccessResponse->getStatusCode())->toBeIn([403, 404]);
    $noAccessResponse->assertDontSee('Насос центробежный НС-1');

    // 2. Пользователь только с AnalysisPermission::View (без DocumentPermission::View и без AnalysisPermission::Update):
    //    видит текст обзора, но не видит ссылку на документ, скачивание и любые действия ревью/изменения.
    $readOnlyReader = techSpecAnalysisReaderWithoutDocumentView();
    actingAs($readOnlyReader);
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertSee('Насос центробежный НС-1')
        ->assertDontSeeHtml($documentUrl)
        ->assertActionHidden('downloadDocument')
        ->assertActionHidden('approve')
        ->assertActionHidden('rejectWithCorrection')
        ->assertActionHidden('reportSourceError');

    // 3. При смене current_version_id на новую версию и установке superseded_at старая карточка остаётся доступной
    //    без 500, но все действия ревью/замечаний скрыты.
    $newVersion = DocumentVersion::factory()->create(['document_id' => $document->id]);
    $document->forceFill(['current_version_id' => $newVersion->id])->save();
    DB::table('prc_ai_analyses')->where('id', $analysis->id)->update(['superseded_at' => now()]);

    actingAs(techSpecOperator());
    Livewire::test(ViewAnalysis::class, ['record' => $analysis->id])
        ->assertSuccessful()
        ->assertActionHidden('approve')
        ->assertActionHidden('rejectWithCorrection')
        ->assertActionHidden('reportSourceError')
        ->assertActionHidden('reportUnitError')
        ->assertActionHidden('reportWrongProduct');

    // 4. При скрытии площадки (is_public = false) доступ к карточке обзора закрывается (404/403).
    Platform::query()->where('id', $document->platform_id)->update(['is_public' => false]);
    $response = get(AnalysisResource::getUrl('view', ['record' => $analysis]));
    expect($response->getStatusCode())->toBeIn([403, 404]);
    $response->assertDontSee('Насос центробежный НС-1');
});
