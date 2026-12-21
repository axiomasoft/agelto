<?php

declare(strict_types=1);

use App\Contracts\Procurement\Platform\PlatformUiExtension;
use App\Contracts\Procurement\Platform\ResolvesExternalCardUrl;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\FixtureClass;
use App\Enums\Procurement\Ai\GoldSource;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\ProcurementStatus;
use App\Enums\Procurement\StatusMappingApplicability;
use App\Filament\Pages\EstimatePipelineControlPage;
use App\Filament\Pages\FinalPromptPage;
use App\Filament\Resources\Procurement\Ai\Fixtures\Pages\CreateFixture;
use App\Filament\Resources\Procurement\Ai\Fixtures\Pages\ViewFixture;
use App\Filament\Resources\Procurement\Ai\PromptSuggestions\Pages\ViewPromptSuggestion;
use App\Filament\Resources\Procurement\Estimates\Pages\CompareEstimateRunsPage;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\Platform\Registries\Pages\EditRegistry;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Pages\CreateStatusMapping;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Pages\ListStatusMappings;
use App\Filament\Resources\Procurement\Process\ControlScopes\Pages\ListControlScopes;
use App\Filament\Resources\Procurement\Process\Incidents\Pages\ListIncidents;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\AnalysisTargetFields;
use App\Guards\Admin\Permissions\Llm\ProviderPermission;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\FixturePermission;
use App\Guards\Admin\Permissions\Procurement\PromptSuggestionPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Platform\StatusMapping;
use App\Models\Procurement\Process\WorkItem;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Authority\ControlRepository;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Platforms\Eis\Card\EisCardCatalog;
use App\Services\Procurement\Estimate\EstimatePipelineTelemetryService;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Fixture\FixtureRegistrar;
use App\Services\Procurement\Fixture\FixtureUploader;
use App\Services\Procurement\Gold\GoldCorpusBuilder;
use App\Services\Procurement\Gold\ScreeningGoldBuilder;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Platform\Contracts\PlatformDefinitionProvider;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Platform\PlatformUiResolver;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use BrowseHub\Database\SchemaTables;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Filament\Resources\Providers\Pages\CreateProvider;
use ControLlm\Filament\Resources\Providers\Pages\EditProvider;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmCall;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Factories\Llm\ProviderFactory;
use Database\Seeders\Platforms\Eis\EisPlatformSeeder;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\Support\Platforms\JsonProcurement\JsonProcurementDefinition;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\AiUiFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PublicationRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\seed;

function r2ValidPdf(string $marker = '1'): string
{
    return "%PDF-1.4\n% marker {$marker}\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
}

function r2ValidXlsx(string $marker = '1'): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'r2_xlsx_');
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><!-- '.$marker.' --></workbook>');
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}

/**
 * Create a second verified call in an independent analysis run without resetting StageRegistry/calls.
 *
 * @return array{string, LlmCall}
 */
function r2SecondVerifiedRunAndCall(string $tag, string $currency = 'USD'): array
{
    $budget = app(FinancialReservationRepository::class);
    $accountId = $currency === 'USD' ? 'fixture-account' : 'r2-account-'.strtolower($currency).'-'.Str::random(6);
    if ($currency !== 'USD') {
        $budget->configureAccount($accountId, $currency, 1, null, 'test', 'round-2 regression');
    }
    $period = $budget->openPeriod($accountId, $currency, '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    $context = new PinnedLlmContext(
        'fixture-provider',
        $accountId,
        'fixture-api/1',
        'fixture-model',
        'route/1',
        ['max_output_tokens' => 4096],
        ['enabled' => false],
    );
    $window = AiFixtures::window($context);
    $work = new WorkId(LedgerFixtures::uuid());
    $input = new ScreeningInput($window->run->documentVersionId, $window->run->representationHash, $window->run->recipe->hash);
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work,
        input: $input,
        inputRevision: $window->run->expectedAnalysisGeneration,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));

    $lease = FinalizeFixtures::running($work);

    $pricing = new PricingSnapshot(
        $currency,
        'fixture-price/1',
        OperationPurpose::Generate,
        1000,
        4096,
        1000,
        false,
        1_000_000,
        1_000_000,
        1_000_000,
        1000,
        0,
        0,
        0,
        'test',
        '2027-01-01T00:00:00Z',
    );
    $plan = new ProviderOperationPlan(
        new RequestIdentity($window->run->recipe->hash->hex, $window->run->screeningInputHash()->hex, OperationPurpose::Generate, 0, $window->run->id->value),
        $window->run->recipe->llm,
        $pricing,
        $lease->workId->value->value,
    );
    $operation = app(AnalysisCallCoordinator::class)->authorize($lease, $window->run->id, $plan, $period);
    FinancialFixtures::claim($operation);

    $raw = json_decode(ScreeningRuntimeFixtures::raw(), true, flags: JSON_THROW_ON_ERROR);
    $raw['document_type'] = 'tech_spec';
    $raw['estimate_cardinality'] = 'none';
    $raw['estimate_subtype'] = null;
    $raw['tags'] = [$tag];
    $body = json_encode([
        'fixture_receipt' => 1,
        'outcome' => 'success',
        'cost' => '0.00200001',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode($raw, JSON_THROW_ON_ERROR)]]]]],
    ], JSON_THROW_ON_ERROR);
    app(RequestLedger::class)->capture(app(RequestRepository::class)->get($operation->physicalCallId), 200, $body);

    $finalizer = app(WorkFinalizer::class);
    $finalizer->finish($lease, app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    $lease2 = FinalizeFixtures::running($work);
    $finalizer->finish($lease2, app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease2)));

    $call = LlmCall::query()->where('physical_call_id', $operation->physicalCallId)->sole();

    return [$window->run->id->value, $call];
}

test('FinalPromptPage locks run ID, removes public responsePayload, blocks cross-run receipts, and returns 403 on post-mount revocation', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);
    [, $runA,, $callA] = AiUiFixtures::accepted(tags: ['run-a-secret-tag']);
    [$runBId, $callB] = r2SecondVerifiedRunAndCall('run-b-secret-tag');

    $reflection = new ReflectionClass(FinalPromptPage::class);
    expect($reflection->hasMethod('responsePayload'))->toBeFalse();
    $runProperty = $reflection->getProperty('run');
    expect($runProperty->getAttributes(Locked::class))->not->toBeEmpty();

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $page = Livewire::test(FinalPromptPage::class, ['run' => $runA->id])
        ->assertSuccessful()
        ->callTableAction('select', $callA)
        ->assertSee('run-a-secret-tag');

    // Cross-run call UUID must resolve to null and never render the other run's receipt.
    $page->set('call', $callB->physical_call_id)
        ->assertDontSee('run-b-secret-tag');
    expect($page->instance()->selectedCall())->toBeNull();

    // Tampering with locked $run property is rejected by Livewire.
    expect(fn () => $page->set('run', $runBId))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Revoking permission after mount aborts subsequent Livewire interactions with 403.
    $analyst->removeRole(AnalystRole::class);

    expect(fn () => $page->callTableAction('select', $callA))
        ->toThrow(ActionNotResolvableException::class);
    $page->set('call', $callA->physical_call_id)->assertForbidden();
    Livewire::test(FinalPromptPage::class, ['run' => $runA->id])->assertForbidden();
});

test('zero executable eval() calls remain anywhere in app/ or tests/', function (): void {
    $evalMatches = [];
    foreach (['app', 'tests', 'config', 'database', 'routes'] as $dir) {
        foreach (Finder::create()->files()->in(base_path($dir))->name('*.php') as $file) {
            $tokens = token_get_all($file->getContents());
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                if (! is_array($token) || $token[0] !== T_EVAL) {
                    continue;
                }
                // Ignore PHP 8.1+ enum case names (`case Eval = 'eval';`), only flag `eval(`.
                $nextNonSpace = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        continue;
                    }
                    $nextNonSpace = $tokens[$j];
                    break;
                }
                if ($nextNonSpace === '(') {
                    $evalMatches[] = $dir.'/'.$file->getRelativePathname();
                    break;
                }
            }
        }
    }

    expect($evalMatches)->toBe([]);
});

test('RegistryForm preserves null markers on seeded EIS catalog, requires {regNumber}, rejects root [], and round-trips {} vs []', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    actingAs($admin);

    // 1. Seed real EIS catalog and perform a name-only edit; null markers on ea615/po615 must survive.
    seed(EisPlatformSeeder::class);
    $eisRegistry = Registry::query()->where('code', 'fz44')->sole();

    Livewire::test(EditRegistry::class, ['record' => $eisRegistry->getKey()])
        ->assertSuccessful()
        ->fillForm(['name' => '44-ФЗ ЕИС (обновлено)'])
        ->call('save')
        ->assertHasNoFormErrors();

    $eisRegistry->refresh();
    expect($eisRegistry->name)->toBe('44-ФЗ ЕИС (обновлено)')
        ->and($eisRegistry->settings['card_url_templates']['ea615']['supplier-results'])->toBeNull()
        ->and($eisRegistry->settings['card_url_templates']['po615']['supplier-results'])->toBeNull()
        ->and($eisRegistry->settings['card_url_templates'])->toEqual((new EisCardCatalog)->cardUrlTemplates());

    // 2. Reject template missing {regNumber} placeholder and reject root [].
    Livewire::test(EditRegistry::class, ['record' => $eisRegistry->getKey()])
        ->fillForm([
            'settings' => json_encode([
                'card_url_templates' => [
                    'ea20' => [
                        'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={id}',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    Livewire::test(EditRegistry::class, ['record' => $eisRegistry->getKey()])
        ->fillForm(['settings' => '[]'])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    // 3. Round-trip root {} and nested empty {} vs [] distinctions in PostgreSQL jsonb.
    $plainRegistry = Registry::factory()->create(['settings' => []]);

    Livewire::test(EditRegistry::class, ['record' => $plainRegistry->getKey()])
        ->fillForm(['settings' => '{}'])
        ->call('save')
        ->assertHasNoFormErrors();

    $rawRootEmpty = DB::table('prc_registries')->where('id', $plainRegistry->id)->value('settings');
    expect(json_decode((string) $rawRootEmpty, associative: false, flags: JSON_THROW_ON_ERROR))->toBeInstanceOf(stdClass::class);

    Livewire::test(EditRegistry::class, ['record' => $plainRegistry->getKey()])
        ->fillForm(['settings' => '{"nested_obj": {}, "nested_arr": []}'])
        ->call('save')
        ->assertHasNoFormErrors();

    $rawNested = DB::table('prc_registries')->where('id', $plainRegistry->id)->value('settings');
    $decodedNested = json_decode((string) $rawNested, associative: false, flags: JSON_THROW_ON_ERROR);
    expect($decodedNested)->toBeInstanceOf(stdClass::class)
        ->and($decodedNested->nested_obj)->toBeInstanceOf(stdClass::class)
        ->and($decodedNested->nested_arr)->toBe([]);

    // Re-open EditRegistry for a name-only edit and confirm nested {} vs [] survive untouched.
    Livewire::test(EditRegistry::class, ['record' => $plainRegistry->getKey()])
        ->fillForm(['name' => 'Реестр после name-only правки'])
        ->call('save')
        ->assertHasNoFormErrors();

    $rawAfterNameEdit = DB::table('prc_registries')->where('id', $plainRegistry->id)->value('settings');
    $decodedAfter = json_decode((string) $rawAfterNameEdit, associative: false, flags: JSON_THROW_ON_ERROR);
    expect($decodedAfter->nested_obj)->toBeInstanceOf(stdClass::class)
        ->and($decodedAfter->nested_arr)->toBe([]);

    // 4. Reject template with both {regNumber} and {unsupported} placeholder braces.
    Livewire::test(EditRegistry::class, ['record' => $eisRegistry->getKey()])
        ->fillForm([
            'settings' => json_encode([
                'card_url_templates' => [
                    'ea20' => [
                        'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={regNumber}&tab={unsupported}',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    // 5. Preserve large JSON integers (98765432109876543210) exact without float conversion during a name-only edit alongside {} and [].
    $bigNumberRegistry = Registry::factory()->create(['settings' => []]);
    DB::table('prc_registries')->where('id', $bigNumberRegistry->id)->update([
        'settings' => '{"big_id": 98765432109876543210, "nested_obj": {}, "nested_arr": []}',
    ]);
    $bigNumberRegistry->refresh();

    Livewire::test(EditRegistry::class, ['record' => $bigNumberRegistry->getKey()])
        ->fillForm(['name' => 'Реестр с большим числом'])
        ->call('save')
        ->assertHasNoFormErrors();

    $rawBig = (string) DB::table('prc_registries')->where('id', $bigNumberRegistry->id)->value('settings');
    $decodedBig = json_decode($rawBig, associative: false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    expect($rawBig)->toContain('98765432109876543210')
        ->and($decodedBig->big_id)->toBe('98765432109876543210')
        ->and($decodedBig->nested_obj)->toBeInstanceOf(stdClass::class)
        ->and($decodedBig->nested_arr)->toBe([]);
});

test('FixtureUploader handles put()===false, DB failure rollback cleanup, and clean retry with zero orphans', function (): void {
    Storage::fake('local');
    Storage::fake('estimates');

    $realTmpPath = tempnam(sys_get_temp_dir(), 'r2_upload_');
    file_put_contents($realTmpPath, r2ValidPdf('atomic-real'));

    $mockUpload = Mockery::mock(TemporaryUploadedFile::class);
    $mockUpload->shouldReceive('getRealPath')->andReturn($realTmpPath);
    $mockUpload->shouldReceive('getClientOriginalExtension')->andReturn('pdf');
    $mockUpload->shouldReceive('getSize')->andReturn(filesize($realTmpPath));
    $mockUpload->shouldReceive('getMimeType')->andReturn('application/pdf');
    $mockUpload->shouldReceive('getClientOriginalName')->andReturn('techspec-atomic.pdf');
    $mockUpload->shouldReceive('readStream')->andReturnUsing(static fn () => fopen($realTmpPath, 'rb'));

    try {
        // 1. Storage put() writes bytes then returns false -> exception, zero DB rows, staging key cleaned!
        $realFakeForPutFalse = Storage::fake('estimates');
        $putFalseDisk = Mockery::mock($realFakeForPutFalse)->makePartial();
        $putFalseDisk->shouldReceive('put')->once()->andReturnUsing(function (string $path, mixed $contents) use ($realFakeForPutFalse): bool {
            $realFakeForPutFalse->put($path, $contents);

            return false;
        });
        Storage::set('estimates', $putFalseDisk);

        expect(fn () => app(FixtureUploader::class)->upload(
            file: $mockUpload,
            title: 'Put false test',
            documentType: AiDocumentType::TechSpec,
            ownerDocumentType: AiDocumentType::TechSpec,
            typeProfile: [],
        ))->toThrow(RuntimeException::class, 'staging key');

        expect(Fixture::query()->count())->toBe(0)
            ->and($realFakeForPutFalse->allFiles())->toBe([]);

        // 1b. Metadata exception (getSize() / getMimeType()) after put() succeeds -> cleans staging key!
        $realFakeForMeta = Storage::fake('estimates');
        $metaFailUpload = Mockery::mock(TemporaryUploadedFile::class);
        $metaFailUpload->shouldReceive('getRealPath')->andReturn($realTmpPath);
        $metaFailUpload->shouldReceive('getClientOriginalExtension')->andReturn('pdf');
        $metaFailUpload->shouldReceive('readStream')->andReturnUsing(static fn () => fopen($realTmpPath, 'rb'));
        $metaFailUpload->shouldReceive('getSize')->once()->andThrow(new RuntimeException('Simulated getSize failure'));

        expect(fn () => app(FixtureUploader::class)->upload(
            file: $metaFailUpload,
            title: 'Meta fail test',
            documentType: AiDocumentType::TechSpec,
            ownerDocumentType: AiDocumentType::TechSpec,
            typeProfile: [],
        ))->toThrow(RuntimeException::class, 'Simulated getSize failure');

        expect(Fixture::query()->count())->toBe(0)
            ->and($realFakeForMeta->allFiles())->toBe([]);

        // 2. move() copy-succeeded + delete-failed rollback -> cleans BOTH staging and destination keys, and retry leaves 1 row + 1 object!
        $realFakeForMove = Storage::fake('estimates');
        $halfFailedMoveDisk = Mockery::mock($realFakeForMove)->makePartial();
        $halfFailedMoveDisk->shouldReceive('move')->once()->andReturnUsing(function (string $from, string $to) use ($realFakeForMove): bool {
            $realFakeForMove->put($to, (string) $realFakeForMove->get($from));

            return false;
        });
        Storage::set('estimates', $halfFailedMoveDisk);

        expect(fn () => app(FixtureUploader::class)->upload(
            file: $mockUpload,
            title: 'Move half-fail test',
            documentType: AiDocumentType::TechSpec,
            ownerDocumentType: AiDocumentType::TechSpec,
            typeProfile: [],
        ))->toThrow(RuntimeException::class, 'promote staged fixture');

        expect(Fixture::query()->count())->toBe(0)
            ->and($realFakeForMove->allFiles())->toBe([]);

        // Re-fake estimates disk for DB failure test.
        Storage::fake('estimates');

        // 3. DB failure after staging upload -> rolls back DB, deletes staging key, zero final objects.
        $shouldFailOnce = true;
        Fixture::saving(static function () use (&$shouldFailOnce): void {
            if ($shouldFailOnce) {
                $shouldFailOnce = false;
                throw new RuntimeException('Simulated DB failure');
            }
        });

        expect(fn () => app(FixtureUploader::class)->upload(
            file: $mockUpload,
            title: 'DB fail test',
            documentType: AiDocumentType::TechSpec,
            ownerDocumentType: AiDocumentType::TechSpec,
            typeProfile: [],
        ))->toThrow(RuntimeException::class, 'Simulated DB failure');

        Fixture::flushEventListeners();

        expect(Fixture::query()->count())->toBe(0)
            ->and(Storage::disk('estimates')->allFiles())->toBe([]);

        // 4. Retry succeeds cleanly with zero staging orphans and matching DB + storage object (1 row + 1 object).
        $fixture = app(FixtureUploader::class)->upload(
            file: $mockUpload,
            title: 'Retry upload',
            documentType: AiDocumentType::TechSpec,
            ownerDocumentType: AiDocumentType::TechSpec,
            typeProfile: [],
        );

        expect($fixture->code)->toBe('NEG-PDF-TECHSPEC-001')
            ->and(Fixture::query()->count())->toBe(1)
            ->and(Storage::disk('estimates')->allFiles())->toBe([$fixture->storage_path]);
    } finally {
        Fixture::flushEventListeners();
        @unlink($realTmpPath);
    }
});

test('FixtureUploader coordinates with FixtureRegistrar, retries code collision without overwriting manifest rows, and enforces strict ZIP/OLE2 signatures', function (): void {
    Storage::fake('local');
    Storage::fake('estimates');

    // 1. Strict content detection rejects damaged ZIP and unrecognized OLE2 regardless of filename extension.
    $damagedZip = tempnam(sys_get_temp_dir(), 'r2_bad_zip_');
    $plainZip = tempnam(sys_get_temp_dir(), 'r2_plain_zip_');
    $unknownOle = tempnam(sys_get_temp_dir(), 'r2_bad_ole_');
    $validOleXls = tempnam(sys_get_temp_dir(), 'r2_good_ole_');
    $goodXlsx = tempnam(sys_get_temp_dir(), 'r2_good_xlsx_');
    $sourceDir = sys_get_temp_dir().'/r2_manifest_src_'.Str::random(8);
    @mkdir($sourceDir, 0777, true);

    try {
        file_put_contents($damagedZip, "PK\x03\x04corrupted-zip-data");
        $zip = new ZipArchive;
        $zip->open($plainZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('hello.txt', 'not an xlsx workbook');
        $zip->close();
        file_put_contents($unknownOle, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\0", 512));
        file_put_contents($validOleXls, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\0", 64)."W\x00o\x00r\x00k\x00b\x00o\x00o\x00k\x00");
        file_put_contents($goodXlsx, r2ValidXlsx('uploader-collision-check'));

        expect(FixtureUploader::validateFileSignature($damagedZip, 'xlsx'))->not->toBeNull()
            ->and(FixtureUploader::validateFileSignature($plainZip, 'xlsx'))->not->toBeNull()
            ->and(FixtureUploader::validateFileSignature($unknownOle, 'xls'))->not->toBeNull()
            ->and(FixtureUploader::validateFileSignature($validOleXls, 'xls'))->toBeNull()
            ->and(FixtureUploader::validateFileSignature($goodXlsx, 'xlsx'))->toBeNull();

        // 2. Import EST-XLSX-KS2-001 via FixtureRegistrar, leave an orphan object at EST-XLSX-KS2-002/source.xlsx,
        //    and simulate a UniqueConstraintViolationException race on first code insert so FixtureUploader retries cleanly!
        $manifestBytes = r2ValidXlsx('manifest-001');
        file_put_contents($sourceDir.'/EST-XLSX-KS2-001.xlsx', $manifestBytes);
        $importErrors = app(FixtureRegistrar::class)->import([
            'code' => 'EST-XLSX-KS2-001',
            'storage_path' => 'EST-XLSX-KS2-001/source.xlsx',
            'source_path' => 'EST-XLSX-KS2-001.xlsx',
            'original_filename' => 'EST-XLSX-KS2-001.xlsx',
            'sha256' => hash('sha256', $manifestBytes),
            'size_bytes' => strlen($manifestBytes),
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'class' => 'est',
            'source_format' => 'xlsx',
            'form' => 'KS2',
            'generator' => null,
            'cluster_id' => 'CL-01',
            'document_type' => 'estimate',
            'owner_document_type' => 'estimate',
            'title' => 'Imported Manifest Fixture',
            'quirks' => [],
            'expected_estimates' => 1,
            'expected_rows' => null,
            'gold_source' => 'deterministic',
            'gold_path' => null,
            'is_verified' => true,
            'notes' => 'Do not overwrite',
        ], 0, 'estimates', $sourceDir, dryRun: false);
        expect($importErrors)->toBe([]);

        // Pre-occupy EST-XLSX-KS2-002/source.xlsx on disk so storage reservation skips 002 and picks 003,
        // AND trigger a code unique collision on first insert attempt by inserting EST-XLSX-KS2-003 during creating().
        Storage::disk('estimates')->put('EST-XLSX-KS2-002/source.xlsx', 'pre-existing-disk-object');

        $simulatedRaceOnce = true;
        Fixture::creating(static function (Fixture $creating) use (&$simulatedRaceOnce, $manifestBytes): void {
            if ($simulatedRaceOnce && $creating->code === 'EST-XLSX-KS2-003') {
                $simulatedRaceOnce = false;
                DB::table('prc_ai_fixtures')->insert([
                    'code' => 'EST-XLSX-KS2-003',
                    'document_type' => 'estimate',
                    'owner_document_type' => 'estimate',
                    'source_format' => 'xlsx',
                    'storage_path' => 'EST-XLSX-KS2-003/source.xlsx',
                    'disk' => 'estimates',
                    'sha256' => hash('sha256', $manifestBytes.'-racer'),
                    'size_bytes' => 10,
                    'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'original_filename' => 'racer.xlsx',
                    'source_path' => 'EST-XLSX-KS2-003/source.xlsx',
                    'title' => 'Concurrent Racer Row',
                    'quirks' => '[]',
                    'type_profile' => '{"class":"est","form":"KS2","gold_source":"none"}',
                    'is_verified' => false,
                ]);
            }
        });

        $xlsxUpload = Mockery::mock(TemporaryUploadedFile::class);
        $xlsxUpload->shouldReceive('getRealPath')->andReturn($goodXlsx);
        $xlsxUpload->shouldReceive('getClientOriginalExtension')->andReturn('xlsx');
        $xlsxUpload->shouldReceive('getSize')->andReturn(filesize($goodXlsx));
        $xlsxUpload->shouldReceive('getMimeType')->andReturn('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $xlsxUpload->shouldReceive('getClientOriginalName')->andReturn('uploaded.xlsx');
        $xlsxUpload->shouldReceive('readStream')->andReturnUsing(static fn () => fopen($goodXlsx, 'rb'));

        $uploaded = app(FixtureUploader::class)->upload(
            file: $xlsxUpload,
            title: 'Uploaded After Manifest',
            documentType: AiDocumentType::Estimate,
            ownerDocumentType: AiDocumentType::Estimate,
            typeProfile: [
                'class' => FixtureClass::Estimate->value,
                'form' => 'KS2',
                'gold_source' => GoldSource::None->value,
            ],
        );

        expect($uploaded->code)->toBe('EST-XLSX-KS2-004')
            ->and(Fixture::query()->where('code', 'EST-XLSX-KS2-001')->sole()->title)->toBe('Imported Manifest Fixture')
            ->and(Storage::disk('estimates')->get('EST-XLSX-KS2-002/source.xlsx'))->toBe('pre-existing-disk-object')
            ->and(Storage::disk('estimates')->exists('EST-XLSX-KS2-003/source.xlsx'))->toBeFalse()
            ->and(Storage::disk('estimates')->exists('EST-XLSX-KS2-004/source.xlsx'))->toBeTrue();
    } finally {
        Fixture::flushEventListeners();
        @unlink($damagedZip);
        @unlink($plainZip);
        @unlink($unknownOle);
        @unlink($validOleXls);
        @unlink($goodXlsx);
        @unlink($sourceDir.'/EST-XLSX-KS2-001.xlsx');
        @rmdir($sourceDir);
    }
});

test('FixtureForm validates magic bytes and non-estimate fixtures work across both gold-build paths (including empty legacy profiles)', function (): void {
    Storage::fake('local');
    Storage::fake('estimates');

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    // 1. Plain text disguised as .pdf is rejected at form boundary with zero DB rows or storage objects.
    Livewire::test(CreateFixture::class)
        ->fillForm([
            'source' => UploadedFile::fake()->createWithContent('spoofed.pdf', 'plain text not a pdf'),
            'title' => 'Поддельный PDF',
            'document_type' => AiDocumentType::TechSpec->value,
            'owner_document_type' => AiDocumentType::TechSpec->value,
            'type_profile' => [],
        ])
        ->call('create')
        ->assertHasFormErrors(['source']);

    expect(Fixture::query()->count())->toBe(0)
        ->and(Storage::disk('estimates')->allFiles())->toBe([]);

    // 2. Valid small PDF non-estimate fixture created through form stores class/form/gold_source and works in both gold builders.
    Livewire::test(CreateFixture::class)
        ->fillForm([
            'source' => UploadedFile::fake()->createWithContent('real-techspec.pdf', r2ValidPdf('gold-check')),
            'title' => 'Настоящее ТЗ',
            'document_type' => AiDocumentType::TechSpec->value,
            'owner_document_type' => AiDocumentType::TechSpec->value,
            'type_profile' => [],
            'notes' => 'Не сметный документ',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $formCreated = Fixture::query()->sole();
    expect($formCreated->type_profile->get('class'))->toBe(FixtureClass::Negative->value)
        ->and($formCreated->type_profile->get('form'))->toBe('TECHSPEC')
        ->and($formCreated->type_profile->get('gold_source'))->toBe(GoldSource::None->value);

    // Also create an already-existing fixture with empty type_profile = [] to verify backwards compatibility.
    $legacyEmpty = Fixture::factory()->create([
        'code' => 'NEG-PDF-TECHSPEC-002',
        'source_format' => 'pdf',
        'storage_path' => 'NEG-PDF-TECHSPEC-002/source.pdf',
        'document_type' => AiDocumentType::TechSpec,
        'owner_document_type' => AiDocumentType::TechSpec,
        'type_profile' => [],
        'notes' => 'Пустой профиль из ранней загрузки',
    ]);

    $goldDir = sys_get_temp_dir().'/r2_gold_'.Str::random(8);
    @mkdir($goldDir, 0777, true);

    try {
        $corpusResult = app(GoldCorpusBuilder::class)->build(
            Fixture::query()->orderBy('code')->get(),
            $goldDir,
            'estimates',
            dryRun: true,
            manifestFixtures: [],
        );
        expect($corpusResult['counts']['skipped'])->toBe(2)
            ->and($corpusResult['counts']['rejected'])->toBe(0);

        $screeningBuilder = app(ScreeningGoldBuilder::class);
        foreach ([$formCreated, $legacyEmpty] as $fixture) {
            $screening = $screeningBuilder->build($fixture);
            expect($screening['action'])->toBe('built')
                ->and($screening['screening']['document_type'])->toBe(AiDocumentType::TechSpec->value)
                ->and($screening['screening']['classification_note'])->toBe($fixture->notes);
        }

        // Valid minimal XLSX upload also succeeds.
        Livewire::test(CreateFixture::class)
            ->fillForm([
                'source' => UploadedFile::fake()->createWithContent('valid.xlsx', r2ValidXlsx('r2-4c')),
                'title' => 'Валидная смета XLSX',
                'document_type' => AiDocumentType::Estimate->value,
                'owner_document_type' => AiDocumentType::Estimate->value,
                'type_profile' => [
                    'class' => FixtureClass::Estimate->value,
                    'form' => 'KS2',
                    'gold_source' => GoldSource::Deterministic->value,
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Fixture::query()->where('code', 'EST-XLSX-KS2-001')->exists())->toBeTrue();

        // 3. ScreeningGoldBuilder interprets estimate-specific fields by profile owner and rejects bad legacy values per-fixture without terminating the batch.
        $mixedOwner = Fixture::factory()->create([
            'code' => 'NEG-XLSX-TECHSPEC-001',
            'source_format' => 'xlsx',
            'storage_path' => 'NEG-XLSX-TECHSPEC-001/source.xlsx',
            'document_type' => AiDocumentType::Estimate,
            'owner_document_type' => AiDocumentType::TechSpec,
            'type_profile' => [
                'class' => FixtureClass::Negative->value,
                'form' => 'TECHSPEC',
                'gold_source' => GoldSource::None->value,
                'expected_estimates' => 'non-numeric-techspec-payload',
            ],
            'notes' => 'Смета в корпусе ТЗ',
        ]);
        $mixedResult = $screeningBuilder->build($mixedOwner);
        expect($mixedResult['action'])->toBe('built')
            ->and($mixedResult['screening']['estimate_cardinality'])->toBe('unknown');

        $badEstimate = Fixture::factory()->create([
            'code' => 'EST-XLSX-KS2-002',
            'source_format' => 'xlsx',
            'storage_path' => 'EST-XLSX-KS2-002/source.xlsx',
            'document_type' => AiDocumentType::Estimate,
            'owner_document_type' => AiDocumentType::Estimate,
            'type_profile' => [
                'class' => FixtureClass::Estimate->value,
                'form' => 'KS2',
                'gold_source' => GoldSource::None->value,
                'expected_estimates' => 'invalid-legacy-number',
            ],
        ]);
        expect($screeningBuilder->build($badEstimate)['action'])->toBe('rejected');

        // Running the full screening gold build across bad fixture (EST-XLSX-KS2-002) followed by valid fixture (EST-XLSX-KS2-003) still builds EST-XLSX-KS2-003!
        Fixture::factory()->create([
            'code' => 'EST-XLSX-KS2-003',
            'source_format' => 'xlsx',
            'storage_path' => 'EST-XLSX-KS2-003/source.xlsx',
            'document_type' => AiDocumentType::Estimate,
            'owner_document_type' => AiDocumentType::Estimate,
            'type_profile' => [
                'class' => FixtureClass::Estimate->value,
                'form' => 'KS2',
                'gold_source' => GoldSource::None->value,
                'expected_estimates' => 1,
            ],
        ]);

        $this->artisan('estimate:gold:build', ['--screening' => true, '--gold-dir' => $goldDir])
            ->assertExitCode(1);
        expect(is_file($goldDir.'/EST-XLSX-KS2-003.screening.json'))->toBeTrue()
            ->and(is_file($goldDir.'/EST-XLSX-KS2-002.screening.json'))->toBeFalse();
    } finally {
        array_map('unlink', glob($goldDir.'/*') ?: []);
        @rmdir($goldDir);
    }
});

test('ProcurementResource::externalCardUrl rejects unsafe URLs returned by ResolvesExternalCardUrl extensions', function (): void {
    $platform = Platform::factory()->create(['code' => 'json']);
    $registry = Registry::factory()->for($platform)->create(['settings' => []]);
    $procurement = Procurement::factory()->for($registry)->create([
        'platform_id' => $platform->id,
        'detail_url' => null,
    ]);

    $extension = new class implements PlatformUiExtension, ResolvesExternalCardUrl
    {
        public static ?string $nextUrl = null;

        public function profileFormSchema(): array
        {
            return [];
        }

        public function procurementProcedureLabel(Procurement $procurement): ?string
        {
            return null;
        }

        public function procurementInfolistSections(Procurement $procurement): array
        {
            return [];
        }

        public function procurementExternalCardUrl(Procurement $procurement): ?string
        {
            return self::$nextUrl;
        }
    };
    $extensionClass = $extension::class;

    $definitionProvider = new class implements PlatformDefinitionProvider
    {
        public static string $ext = '';

        public function definition(): PlatformDefinition
        {
            return new PlatformDefinition(...array_replace(
                get_object_vars((new JsonProcurementDefinition)->definition()),
                ['uiExtension' => self::$ext],
            ));
        }
    };
    $definitionProvider::$ext = $extensionClass;

    config()->set('platforms.definitions', ['json' => $definitionProvider::class]);
    app()->instance($extensionClass, $extension);
    app()->forgetInstance(PlatformRegistry::class);
    app()->forgetInstance(PlatformUiResolver::class);

    foreach (['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'https://user:pass@evil.test/card'] as $unsafe) {
        $extension::$nextUrl = $unsafe;
        expect(ProcurementResource::externalCardUrl($procurement))->toBeNull();
    }

    $extension::$nextUrl = 'https://zakupki.gov.ru/card/123';
    expect(ProcurementResource::externalCardUrl($procurement))->toBe('https://zakupki.gov.ru/card/123');
});

test('ListControlScopes batches only current-page platforms, excludes unrelated platforms, and keeps constant query count', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $p1 = Platform::factory()->create(['code' => 'r2-plat-1', 'name' => 'Площадка 1']);
    $p2 = Platform::factory()->create(['code' => 'r2-plat-2', 'name' => 'Площадка 2']);
    $unrelated = Platform::factory()->create(['code' => 'r2-unrelated', 'name' => 'Несвязанная площадка']);

    app(ProcessTransaction::class)->run(function () use ($p1, $p2): void {
        app(ControlRepository::class)->ensureScopes([
            ...SourceCatalogSync::platformScopes($p1->code),
            ...SourceCatalogSync::platformScopes($p2->code),
        ]);
    });

    AdminPresentation::clearCaches();
    Livewire::test(ListControlScopes::class)->assertSuccessful();

    AdminPresentation::clearCaches();
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListControlScopes::class)
        ->assertSuccessful()
        ->assertSee('Площадка 1')
        ->assertSee('Площадка 2');
    $smallQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $platformQueriesSmall = array_values(array_filter(
        $smallQueries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'prc_platforms'),
    ));
    expect($platformQueriesSmall)->toHaveCount(1)
        ->and($platformQueriesSmall[0]['bindings'])->not->toContain($unrelated->code);

    // Add more scopes on page and verify query count does not grow per row.
    $extra = Platform::factory()->count(4)->create();
    app(ProcessTransaction::class)->run(function () use ($extra): void {
        foreach ($extra as $platform) {
            app(ControlRepository::class)->ensureScopes(SourceCatalogSync::platformScopes($platform->code));
        }
    });

    AdminPresentation::clearCaches();
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListControlScopes::class)->assertSuccessful();
    $largeQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($largeQueries))->toBe(count($smallQueries));

    // IncidentsTable also batches platform scope keys once per page with constant query count.
    app(ProcessTransaction::class)->run(function () use ($p1, $p2): void {
        app(IncidentRepository::class)->open(
            LedgerFixtures::hash('r2-inc-1'),
            "acquisition:platform:{$p1->code}",
            'r2_inc_kind',
            [],
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
        );
        app(IncidentRepository::class)->open(
            LedgerFixtures::hash('r2-inc-2'),
            "acquisition:platform:{$p2->code}",
            'r2_inc_kind',
            [],
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
        );
    });

    AdminPresentation::clearCaches();
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListIncidents::class)
        ->assertSuccessful()
        ->assertSee('Площадка 1')
        ->assertSee('Площадка 2');
    $incidentSmallQueries = DB::getQueryLog();
    DB::disableQueryLog();

    $incidentPlatformQueries = array_values(array_filter(
        $incidentSmallQueries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'prc_platforms'),
    ));
    expect($incidentPlatformQueries)->toHaveCount(1)
        ->and($incidentPlatformQueries[0]['bindings'])->not->toContain($unrelated->code);

    app(ProcessTransaction::class)->run(function () use ($extra): void {
        foreach ($extra as $idx => $platform) {
            app(IncidentRepository::class)->open(
                LedgerFixtures::hash('r2-inc-extra-'.$idx),
                "acquisition:platform:{$platform->code}",
                'r2_inc_kind',
                [],
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
                LedgerFixtures::uuid(),
            );
        }
    });

    AdminPresentation::clearCaches();
    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ListIncidents::class)->assertSuccessful();
    $incidentLargeQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(count($incidentLargeQueries))->toBe(count($incidentSmallQueries));
});

test('ViewEstimate and AnalysisTargetFields find and resolve eligible accounts and targets beyond the first 200', function (): void {
    config(['llm.agenthub.enabled' => true]);
    app()->instance(StageRegistry::class, new StageRegistry);
    [, $run] = AiUiFixtures::accepted();

    $provider = ProviderFactory::new()->create(['is_active' => true]);

    $bulkAccount = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'budget_account_id' => 'bulk-budget',
        'label' => 'AAA Bulk Account',
        'execution_via' => 'agenthub_api',
        'remote_connection_id' => 'default',
        'remote_account_id' => (string) Str::uuid7(),
        'remote_provider' => 'openai',
        'billing_mode' => 'subscription',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $now = now();
    $modelRows = [];
    for ($i = 1; $i <= 205; $i++) {
        $modelRows[] = [
            'model_key' => 'gpt-5.4-r2-'.$i,
            'vendor' => 'openai',
            'complexity_tier' => 'standard',
            'display_name' => 'GPT 5.4 R2 '.$i,
            'allowed_efforts' => json_encode(['medium', 'high'], JSON_THROW_ON_ERROR),
            'capabilities' => json_encode([], JSON_THROW_ON_ERROR),
            'pricing' => json_encode([], JSON_THROW_ON_ERROR),
            'context_window_tokens' => 128000,
            'max_output_tokens' => 16384,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    DB::table('llm_models')->insert($modelRows);

    $modelIds = DB::table('llm_models')
        ->where('model_key', 'like', 'gpt-5.4-r2-%')
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $bulkRows = [];
    foreach ($modelIds as $index => $modelId) {
        $bulkRows[] = [
            'id' => (string) Str::uuid7(),
            'account_id' => $bulkAccount->id,
            'model_id' => $modelId,
            'remote_model_id' => 'gpt-5.4-r2-'.($index + 1),
            'quota_group' => 'default',
            'allowed_efforts' => json_encode(['medium'], JSON_THROW_ON_ERROR),
            'capabilities_override' => json_encode([], JSON_THROW_ON_ERROR),
            'availability' => 'available',
            'priority' => $index + 1,
            'is_available_remote' => true,
            'locally_enabled' => true,
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    DB::table('llm_execution_targets')->insert($bulkRows);

    $beyondModel = LlmModel::query()->create([
        'model_key' => 'gpt-5.4-beyond-200',
        'vendor' => 'openai',
        'complexity_tier' => 'standard',
        'display_name' => 'GPT 5.4 Beyond 200',
        'allowed_efforts' => ['high'],
        'capabilities' => [],
        'pricing' => [],
        'context_window_tokens' => 128000,
        'max_output_tokens' => 16384,
        'is_active' => true,
    ]);

    $beyondAccount = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'budget_account_id' => 'beyond-budget',
        'label' => 'ZZZ Beyond-200 Account',
        'execution_via' => 'agenthub_api',
        'remote_connection_id' => 'eu',
        'remote_account_id' => (string) Str::uuid7(),
        'remote_provider' => 'openai',
        'billing_mode' => 'subscription',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $beyondTarget = ExecutionTarget::query()->create([
        'id' => (string) Str::uuid7(),
        'account_id' => $beyondAccount->id,
        'model_id' => $beyondModel->id,
        'remote_model_id' => 'gpt-5.4-beyond-200',
        'quota_group' => 'default',
        'allowed_efforts' => ['high'],
        'availability' => 'available',
        'priority' => 999,
        'is_available_remote' => true,
        'locally_enabled' => true,
        'synced_at' => $now,
    ]);

    // 1. AnalysisTargetFields search + label resolution finds the 206th target.
    $modelSearch = AnalysisTargetFields::modelOptions('ZZZ Beyond-200');
    expect($modelSearch['AgentHub'] ?? [])->toHaveKey('agenthub:'.$beyondTarget->id)
        ->and(AnalysisTargetFields::modelOptionLabel('agenthub:'.$beyondTarget->id))->toContain('ZZZ Beyond-200 Account');

    // 2. ViewEstimate account & target selectors find the beyond-200 account and target.
    $estimate = Estimate::factory()->create([
        'analysis_id' => null,
        'document_version_id' => $run->document_version_id,
        'analysis_run_id' => $run->id,
    ]);

    $operator = User::factory()->create();
    $operator->assignRole([AnalystRole::class, OperatorRole::class]);
    actingAs($operator);

    $accountKey = 'eu|'.$beyondAccount->id;

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->mountAction('launchCandidate')
        ->set('mountedActions.0.data.source', 'agenthub')
        ->assertFormFieldExists('account', 'mountedActionSchema0', function (Select $field) use ($accountKey): bool {
            expect($field->getSearchResults('ZZZ Beyond-200'))->toHaveKey($accountKey)
                ->and($field->state($accountKey)->getOptionLabel())->toContain('ZZZ Beyond-200 Account');

            return true;
        })
        ->set('mountedActions.0.data.account', $accountKey)
        ->assertFormFieldExists('target', 'mountedActionSchema0', function (Select $field) use ($beyondTarget): bool {
            expect($field->getSearchResults('gpt-5.4-beyond-200'))->toHaveKey($beyondTarget->id)
                ->and($field->state($beyondTarget->id)->getOptionLabel())->toContain('GPT 5.4 Beyond 200');

            return true;
        });

    // 3. Two eligible accounts: selecting bulkAccount must NOT resolve, search, or accept beyondTarget from beyondAccount!
    $bulkAccountKey = 'default|'.$bulkAccount->id;
    $runsBeforeCrossAccount = DB::table('prc_analysis_runs')->count();

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->mountAction('launchCandidate')
        ->set('mountedActions.0.data.source', 'agenthub')
        ->set('mountedActions.0.data.account', $bulkAccountKey)
        ->assertFormFieldExists('target', 'mountedActionSchema0', function (Select $field) use ($beyondTarget): bool {
            expect($field->getSearchResults('gpt-5.4-beyond-200'))->toBe([])
                ->and($field->state($beyondTarget->id)->getOptionLabel(withDefault: false))->toBeNull();

            return true;
        })
        ->set('mountedActions.0.data.target', $beyondTarget->id)
        ->set('mountedActions.0.data.mode', AnalysisInputMode::AttachedDocumentDialogue->value)
        ->callMountedAction()
        ->assertHasActionErrors(['target']);

    expect(DB::table('prc_analysis_runs')->count())->toBe($runsBeforeCrossAccount);
});

test('telemetry separates currencies in reuse savings, paginates accounts/workstations independently with page-scoped quota snapshots, and searches top-up accounts beyond 100', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);

    // 1. Multi-currency reuse savings must NOT sum USD + RUB into USD.
    [, $usdRun,, $usdCall] = AiUiFixtures::accepted();
    [$rubRunId, $rubCall] = r2SecondVerifiedRunAndCall('rub-reuse-call', 'RUB');

    DB::statement('ALTER TABLE llm_provider_calls DISABLE TRIGGER llm_call_identity');
    DB::table('llm_provider_calls')->where('physical_call_id', $usdCall->physical_call_id)->update(['cost_actual' => '1.25000000']);
    DB::table('llm_provider_calls')->where('physical_call_id', $rubCall->physical_call_id)->update(['cost_actual' => '250.00000000']);
    DB::statement('ALTER TABLE llm_provider_calls ENABLE TRIGGER llm_call_identity');

    $reusedUsdRun = (string) Str::uuid7();
    $reusedRubRun = (string) Str::uuid7();
    foreach ([[$reusedUsdRun, $usdRun->id, 10], [$reusedRubRun, $rubRunId, 11]] as [$id, $basisRunId, $gen]) {
        $recipeHashHex = hash('sha256', $id);
        DB::insert(
            "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
             SELECT decode(?, 'hex'), d.recipe_json, clock_timestamp()
             FROM prc_analysis_runs r
             JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
             WHERE r.id = ?
             ON CONFLICT (recipe_hash) DO NOTHING",
            [$recipeHashHex, $basisRunId],
        );
        DB::insert(
            "INSERT INTO prc_analysis_runs
                (id, document_version_id, representation_id, representation_hash, recipe_schema_version,
                 recipe_hash, generation, expected_document_head_generation, expected_analysis_generation,
                 requested_reason, publication_status, reused_from_run_id)
             SELECT ?, document_version_id, representation_id, representation_hash, recipe_schema_version,
                    decode(?, 'hex'), ?, expected_document_head_generation, ?, 'reuse-test', 'pending', ?
             FROM prc_analysis_runs WHERE id = ?",
            [$id, $recipeHashHex, $gen, $gen, $basisRunId, $basisRunId],
        );
    }

    $telemetry = app(EstimatePipelineTelemetryService::class)->snapshot();
    expect($telemetry['dedup_reuse']['estimated_saved_usd'])->toBe('1.25')
        ->and($telemetry['dedup_reuse']['estimated_saved_by_currency'])->toBe(['RUB' => '250.00', 'USD' => '1.25']);

    // 2. Create 105 accounts (with quota snapshots) and 18 workstations.
    $provider = ProviderFactory::new()->create();
    $accounts = [];
    for ($i = 1; $i <= 105; $i++) {
        $label = sprintf('Acc-%03d', $i);
        $account = LlmAccount::query()->create([
            'id' => (string) Str::uuid7(),
            'provider_id' => $provider->id,
            'execution_via' => 'direct_api',
            'label' => $label,
            'budget_account_id' => 'b-'.$i,
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'status' => 'active',
            'max_concurrency' => 2,
            'active_inflight' => 0,
            'credit_deposited_micros' => 1_000_000,
            'ledger_spent_micros' => 0,
            'ledger_reserved_micros' => 0,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ]);
        $accounts[] = $account;
        if ($i <= 15) {
            LlmAccountQuotaSnapshot::query()->create([
                'account_id' => $account->id,
                'quota_group' => 'default',
                'window_5h_state' => 'ok',
                'window_5h_used_fraction' => 0.1,
                'window_7d_state' => 'ok',
                'window_7d_used_fraction' => 0.1,
                'extra_windows' => [],
                'synced_at' => now(),
            ]);
        }
    }

    for ($w = 1; $w <= 18; $w++) {
        DB::table(SchemaTables::table('workstations'))->insert([
            'id' => (string) Str::uuid7(),
            'name' => sprintf('ws-%02d', $w),
            'token_hash' => hash('sha256', 'ws-r2-'.$w),
            'enabled' => true,
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // Verify quota snapshots query only loads page-2 accounts, and paginators advance independently.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $page2Snapshot = app(EstimatePipelineTelemetryService::class)->snapshot(accountsPage: 2, accountsPerPage: 12, workstationsPage: 1, workstationsPerPage: 15);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $quotaQueries = array_values(array_filter(
        $queries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'llm_account_quota_snapshots'),
    ));
    expect($quotaQueries)->toHaveCount(1)
        ->and(count($quotaQueries[0]['bindings']))->toBe(12)
        ->and($page2Snapshot['llm_accounts']->currentPage())->toBe(2)
        ->and($page2Snapshot['workstations']->currentPage())->toBe(1);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $operator->grantPermission(ProviderPermission::Update);
    actingAs($operator);

    $controlPage = Livewire::test(EstimatePipelineControlPage::class)
        ->assertSuccessful()
        ->assertSee('Acc-001')
        ->assertDontSee('Acc-013')
        ->assertSee('ws-01')
        ->assertDontSee('ws-16');

    $controlPage->call('setPage', 2, 'accountsPage')
        ->assertSee('Acc-013')
        ->assertSee('ws-01')
        ->assertDontSee('ws-16');

    $controlPage->call('setPage', 2, 'workstationsPage')
        ->assertSee('Acc-013')
        ->assertSee('ws-16');

    // 3. Top-up selector finds the 105th account via SQL search before limit and executes top-up.
    $account105 = $accounts[104];
    $controlPage->mountAction('recordTopUp')
        ->assertFormFieldExists('account_id', 'mountedActionSchema0', function (Select $field) use ($account105): bool {
            expect($field->getSearchResults('Acc-105'))->toHaveKey($account105->id)
                ->and($field->state($account105->id)->getOptionLabel())->toContain('Acc-105');

            return true;
        })
        ->set('mountedActions.0.data.account_id', $account105->id)
        ->set('mountedActions.0.data.amount_usd', '25.00')
        ->set('mountedActions.0.data.reason', 'Пополнение 105-го аккаунта')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($account105->fresh()->credit_deposited_micros)->toBe(26_000_000);
});

test('ProviderForm rejects uppercase OpenAI code and StatusMapping Form/Table search bounded platforms beyond 50', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    actingAs($admin);

    // 9a: ProviderForm rejects uppercase 'OpenAI' on create & edit.
    Livewire::test(CreateProvider::class)
        ->fillForm([
            'code' => 'OpenAI',
            'driver' => 'openai',
            'transport_kind' => 'direct_api',
        ])
        ->call('create')
        ->assertHasFormErrors(['code']);

    $provider = ProviderFactory::new()->create(['code' => 'openai-valid', 'driver' => 'openai']);
    Livewire::test(EditProvider::class, ['record' => $provider->getKey()])
        ->fillForm(['code' => 'OpenAI'])
        ->call('save')
        ->assertHasFormErrors(['code']);

    // 9b: StatusMappingForm and StatusMappingsTable use bounded search + label lookup (55+ platforms).
    $platforms = [];
    for ($i = 1; $i <= 55; $i++) {
        $platforms[] = Platform::factory()->create([
            'code' => sprintf('r2-sm-%03d', $i),
            'name' => sprintf('Площадка %03d', $i),
        ]);
    }
    $targetPlatform = $platforms[54];
    $registry = Registry::factory()->for($targetPlatform)->create(['name' => 'Реестр 055']);
    $mapping = StatusMapping::factory()->for($registry)->create([
        'source_stage' => 'Этап 055',
        'canonical_status' => ProcurementStatus::Bidding->value,
    ]);

    Livewire::test(CreateStatusMapping::class)
        ->fillForm(['applicability' => StatusMappingApplicability::Registry->value])
        ->assertFormFieldExists('selected_platform_id', function (Select $field) use ($targetPlatform): bool {
            expect(count($field->getOptions()))->toBeLessThanOrEqual(50)
                ->and($field->getSearchResults('Площадка 055'))->toHaveKey((string) $targetPlatform->id)
                ->and($field->state($targetPlatform->id)->getOptionLabel())->toBe('Площадка 055');

            return true;
        });

    Livewire::test(ListStatusMappings::class)
        ->assertSuccessful()
        ->filterTable('platform', $targetPlatform->id)
        ->assertCanSeeTableRecords([$mapping]);

    $tableComponent = Livewire::test(ListStatusMappings::class);
    /** @var SelectFilter $platformFilter */
    $platformFilter = $tableComponent->instance()->getTable()->getFilter('platform');
    expect(count($platformFilter->getOptions()))->toBeLessThanOrEqual(50);
});

test('CompareEstimateRunsPage paginates totals independently from item page changes', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);

    [, $lease, $input, $window] = PublicationRuntimeFixtures::ready();
    app(WorkFinalizer::class)->finish($lease, app(PublicationHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    $basis = $window->run;

    $period = DB::table('llm_budget_periods')->soleValue('id');
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connection = new AnalysisProviderConnection($basis->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret');
    app(AnalysisProviderConnections::class)->register($connection, name: 'local');

    $runAId = $basis->id->value;
    $runBId = app(LaunchCandidateAnalysisAction::class)->launch(
        new CandidateLaunchCommand(ProcessUuid::random()->value, $basis->documentVersionId, $runAId, AnalysisInputMode::WindowedStructured, 'local'),
    );

    $windowId = DB::table('prc_analysis_windows')->where('run_id', $runBId)->soleValue('id');
    assert(is_string($windowId));
    $analyses = app(AnalysisRepository::class);
    $candWindow = $analyses->windowsForRun($analyses->getRun(new ProcessUuid($runBId)))[$windowId];
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_window_id', $windowId)->soleValue('id')));
    $candLease = FinalizeFixtures::running($work);
    ExtractionRuntimeFixtures::capture($candLease, $candWindow, $period, str_replace('9007199254740993.01', '112.34', AiFixtures::raw()));
    $extInput = new ExtractionWindowInput($candWindow->run->id, $candWindow->windowKey, $candWindow->run->recipe->hash);
    app(WorkFinalizer::class)->finish($candLease, app(ExtractionHandler::class)->execute($extInput, app(ExecutionContextFactory::class)->open($candLease)));
    $candLease2 = FinalizeFixtures::running($work);
    app(WorkFinalizer::class)->finish($candLease2, app(ExtractionHandler::class)->execute($extInput, app(ExecutionContextFactory::class)->open($candLease2)));

    $pubWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('analysis_run_id', $runBId)->where('stage', StageCode::Publication->value)->soleValue('id')));
    $pubLease = FinalizeFixtures::running($pubWork);
    app(WorkFinalizer::class)->finish($pubLease, app(PublicationHandler::class)->execute(
        new PublicationInput($candWindow->run->id, $candWindow->run->recipe->hash, 1),
        app(ExecutionContextFactory::class)->open($pubLease),
    ));

    $estimateA = Estimate::query()->where('analysis_run_id', $runAId)->sole();

    Item::factory()->count(55)->for($estimateA)->create();
    $totalsRows = [];
    for ($i = 1; $i <= 25; $i++) {
        $totalsRows[] = [
            'estimate_id' => $estimateA->id,
            'position' => $i,
            'kind' => 'total',
            'label' => sprintf('Итог-%02d', $i),
            'amount' => '100.00',
        ];
    }
    DB::table('prc_estimate_totals')->insert($totalsRows);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page = Livewire::withQueryParams(['right_run_id' => $runBId])
        ->test(CompareEstimateRunsPage::class, ['record' => $estimateA->id])
        ->assertSuccessful()
        ->assertSee('Итог-01')
        ->assertDontSee('Итог-25');
    $page->call('setPage', 2)
        ->assertDontSee('Итог-25');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $totalsQueries = array_values(array_filter(
        $queries,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'prc_estimate_totals')
            && str_contains((string) ($entry['query'] ?? ''), '"t"."label"'),
    ));
    expect($totalsQueries)->not->toBeEmpty();
    foreach ($totalsQueries as $q) {
        expect(stripos((string) $q['query'], 'limit'))->not->toBeFalse();
        if (str_contains(strtolower((string) $q['query']), 'limit ?')) {
            expect($q['bindings'])->toContain(21);
        } else {
            expect(stripos((string) $q['query'], 'limit 21'))->not->toBeFalse();
        }
    }

    $page->call('setPage', 2, 'totalsPage')
        ->assertSee('Итог-25');
});

test('ViewFixture run and ViewPromptSuggestion approve/reject abort with HTTP 403 and zero side effects via callMountedAction when mutation permission is revoked while retaining view access', function (): void {
    // 1. ViewFixture::runAction()
    $fixtureUser = User::factory()->create();
    $fixtureUser->grantPermission(FixturePermission::ViewAny);
    $fixtureUser->grantPermission(FixturePermission::View);
    $fixtureUser->grantPermission(AnalysisPermission::Create);
    actingAs($fixtureUser);

    $fixture = Fixture::factory()->est()->create();

    $viewFixture = Livewire::test(ViewFixture::class, ['record' => $fixture->getKey()])
        ->assertSuccessful()
        ->mountAction('run');

    // Revoke ONLY AnalysisPermission::Create while retaining FixturePermission::View.
    $fixtureUser->revokePermission(AnalysisPermission::Create);
    expect($fixtureUser->hasPermission(FixturePermission::View))->toBeTrue();

    $workCountBefore = WorkItem::query()->count();
    $viewFixture->callMountedAction()->assertForbidden();
    expect(WorkItem::query()->count())->toBe($workCountBefore);

    // 2. ViewPromptSuggestion::approveAction() & rejectAction()
    $suggestionUser = User::factory()->create();
    $suggestionUser->grantPermission(PromptSuggestionPermission::ViewAny);
    $suggestionUser->grantPermission(PromptSuggestionPermission::View);
    $suggestionUser->grantPermission(PromptSuggestionPermission::Update);
    actingAs($suggestionUser);

    $suggestion = PromptSuggestion::factory()->create();

    $viewApprove = Livewire::test(ViewPromptSuggestion::class, ['record' => $suggestion->getKey()])
        ->assertSuccessful()
        ->mountAction('approve');

    $viewReject = Livewire::test(ViewPromptSuggestion::class, ['record' => $suggestion->getKey()])
        ->assertSuccessful()
        ->mountAction('reject')
        ->set('mountedActions.0.data.decision_note', 'отказ после отзыва прав');

    // Revoke ONLY PromptSuggestionPermission::Update while retaining PromptSuggestionPermission::View.
    $suggestionUser->revokePermission(PromptSuggestionPermission::Update);
    expect($suggestionUser->hasPermission(PromptSuggestionPermission::View))->toBeTrue();

    $viewApprove->callMountedAction()->assertForbidden();
    $viewReject->callMountedAction()->assertForbidden();

    expect($suggestion->fresh()->status)->toBe(PromptSuggestionStatus::Pending)
        ->and($suggestion->fresh()->decided_by)->toBeNull();
});
