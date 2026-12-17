<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Authority\AnalysisSubjects;
use App\Dto\Procurement\Process\Authority\LockedSubject;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ListingInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\StatusRefreshInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Services\Procurement\Process\Execution\FailurePolicy;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use Tests\Support\ProcessCore\ContractFixtures as F;

function makeAnalysisLockedMap(
    int $documentId = 10,
    int $versionId = 20,
    int $documentCurrentVersionId = 20,
    int $documentHeadGeneration = 3,
    ?ProcessUuid $runId = null,
    int $runHeadGeneration = 5,
    int $expectedDocumentHeadGeneration = 3,
    int $expectedAnalysisGeneration = 7,
    int $versionAnalysisGeneration = 7,
    ?ProcessUuid $versionCurrentRunId = null,
    ?ContentHash $runRecipeHash = null,
    AnalysisRunRole $runRole = AnalysisRunRole::Default,
    bool $includeDocument = true,
    bool $includeVersion = true,
    bool $includeRun = true,
): array {
    $runId ??= F::id(100);
    $versionCurrentRunId ??= new ProcessUuid($runId->value);
    $runRecipeHash ??= ContentHash::of('recipe-v1');

    $locked = [];

    if ($includeDocument) {
        $docKey = new SubjectKey(SubjectKind::Document, $documentId);
        $locked[$docKey->key()] = new LockedSubject(
            subject: $docKey,
            headGeneration: $documentHeadGeneration,
            inputRevision: null,
            currentDocumentVersionId: $documentCurrentVersionId,
        );
    }

    if ($includeVersion) {
        $verKey = new SubjectKey(SubjectKind::DocumentVersion, $versionId);
        $locked[$verKey->key()] = new LockedSubject(
            subject: $verKey,
            headGeneration: 1,
            inputRevision: null,
            analysisGeneration: $versionAnalysisGeneration,
            currentAnalysisRunId: $versionCurrentRunId,
        );
    }

    if ($includeRun) {
        $runKey = new SubjectKey(SubjectKind::AnalysisRun, $runId);
        $locked[$runKey->key()] = new LockedSubject(
            subject: $runKey,
            headGeneration: $runHeadGeneration,
            inputRevision: null,
            recipeHash: $runRecipeHash,
            expectedDocumentHeadGeneration: $expectedDocumentHeadGeneration,
            expectedAnalysisGeneration: $expectedAnalysisGeneration,
            runRole: $runRole,
        );
    }

    return $locked;
}

function makeScreeningLockedMap(
    int $documentId = 10,
    int $versionId = 20,
    int $documentCurrentVersionId = 20,
    int $documentHeadGeneration = 4,
    int $versionAnalysisGeneration = 9,
    int $versionExpectedDocHead = 4,
    ?ContentHash $recipeHash = null,
    ?ContentHash $representationHash = null,
    bool $includeDocument = true,
    bool $includeVersion = true,
): array {
    $recipeHash ??= ContentHash::of('screening-recipe');
    $representationHash ??= ContentHash::of('representation');
    $locked = [];

    if ($includeDocument) {
        $docKey = new SubjectKey(SubjectKind::Document, $documentId);
        $locked[$docKey->key()] = new LockedSubject(
            subject: $docKey,
            headGeneration: $documentHeadGeneration,
            inputRevision: null,
            currentDocumentVersionId: $documentCurrentVersionId,
        );
    }

    if ($includeVersion) {
        $verKey = new SubjectKey(SubjectKind::DocumentVersion, $versionId);
        $locked[$verKey->key()] = new LockedSubject(
            subject: $verKey,
            headGeneration: 1,
            inputRevision: null,
            analysisGeneration: $versionAnalysisGeneration,
            expectedDocumentHeadGeneration: $versionExpectedDocHead,
            currentAnalysisRecipeHash: $recipeHash,
            currentAnalysisRepresentationHash: $representationHash,
        );
    }

    return $locked;
}

// ============================================================================
// FailurePolicy
// ============================================================================

test('FailurePolicy::counted исчерпывающе классифицирует все DeferralReason::cases()', function (): void {
    $countedReasons = [
        DeferralReason::AttemptsExhausted,
        DeferralReason::DependencyUnavailable,
        DeferralReason::StorageUnavailable,
        DeferralReason::ConverterUnavailable,
        DeferralReason::ProviderUnavailable,
        DeferralReason::ProviderUploadUnavailable,
        DeferralReason::SliceExhausted,
        DeferralReason::ItemRetry,
    ];
    $uncountedReasons = [
        DeferralReason::ProxyWait,
        DeferralReason::NoRoute,
        DeferralReason::TargetCooldown,
        DeferralReason::RateLimit,
        DeferralReason::CapacityWait,
        DeferralReason::StatusRefreshBudget,
        DeferralReason::ProviderBudget,
        DeferralReason::WaitingRemoteJob,
        DeferralReason::WaitingReference,
        DeferralReason::LeaseRecovery,
        DeferralReason::HandlerFault,
    ];

    expect(count($countedReasons) + count($uncountedReasons))->toBe(count(DeferralReason::cases()));

    foreach (DeferralReason::cases() as $reason) {
        $expected = in_array($reason, $countedReasons, true);
        expect(FailurePolicy::counted($reason))->toBe($expected, "Unexpected counted() for {$reason->value}");
    }
});

test('FailurePolicy::blockedErrorCode исчерпывающе проверяет все BlockedReason::cases() при handlerHealthy true и false', function (): void {
    foreach (BlockedReason::cases() as $reason) {
        $expectedHealthy = match ($reason) {
            BlockedReason::Paused => null,
            default => $reason->value,
        };
        $expectedUnhealthy = match ($reason) {
            BlockedReason::Paused, BlockedReason::HandlerHold => null,
            default => $reason->value,
        };

        expect(FailurePolicy::blockedErrorCode($reason, true))->toBe($expectedHealthy, "{$reason->value} healthy")
            ->and(FailurePolicy::blockedErrorCode($reason, false))->toBe($expectedUnhealthy, "{$reason->value} unhealthy");
    }
});

test('FailurePolicy::tier исчерпывающе проверяет все WorkState, BlockedReason, ItemFailureReason и unknown/null', function (): void {
    // 1. Все WorkState !== FailedItem / Blocked возвращают null даже с валидными reason/code
    foreach (WorkState::cases() as $state) {
        if ($state === WorkState::FailedItem || $state === WorkState::Blocked) {
            continue;
        }
        expect(FailurePolicy::tier($state, BlockedReason::DeferralLimit->value, ItemFailureReason::InvalidInput->value))
            ->toBeNull("Expected null tier for state {$state->value}");
    }

    // 2. WorkState::FailedItem: InvalidInput vs остальные ItemFailureReason и произвольный код
    foreach (ItemFailureReason::cases() as $itemReason) {
        $expected = $itemReason === ItemFailureReason::InvalidInput ? 'structural' : 'auto_retry_exhausted';
        expect(FailurePolicy::tier(WorkState::FailedItem, null, $itemReason->value))->toBe($expected);
    }
    expect(FailurePolicy::tier(WorkState::FailedItem, BlockedReason::DocumentQuality->value, 'custom_error'))
        ->toBe('auto_retry_exhausted');

    // 3. WorkState::Blocked: все BlockedReason::cases()
    $expectedByBlockedReason = [
        BlockedReason::HandlerFaultLimit->value => 'auto_retry_exhausted',
        BlockedReason::DeferralLimit->value => 'auto_retry_exhausted',
        BlockedReason::ConverterPolicyIncompatible->value => 'resource_limit',
        BlockedReason::DocumentQuality->value => 'structural',
        BlockedReason::AiResponseInvalid->value => 'structural',
        BlockedReason::ModelRefusal->value => 'structural',
        BlockedReason::ModelResponseIncomplete->value => 'structural',
        BlockedReason::UnsupportedProviderOutcome->value => 'structural',
        BlockedReason::ExtractionIncomplete->value => 'structural',
        BlockedReason::SemanticReviewRequired->value => 'structural',
        BlockedReason::ChunkConflict->value => 'structural',
        BlockedReason::PdfExtractionRouteUnavailable->value => 'structural',
        BlockedReason::InvalidRecipeConfiguration->value => 'structural',
        BlockedReason::PreparationRecipeMismatch->value => 'structural',
        BlockedReason::Paused->value => null,
        BlockedReason::HandlerHold->value => null,
        BlockedReason::HandlerNotActivated->value => null,
        BlockedReason::ProviderResultUnknown->value => null,
        BlockedReason::PolicyReview->value => null,
    ];
    expect($expectedByBlockedReason)->toHaveCount(count(BlockedReason::cases()));

    foreach (BlockedReason::cases() as $blockedReason) {
        expect(FailurePolicy::tier(WorkState::Blocked, $blockedReason->value, 'ignored'))
            ->toBe($expectedByBlockedReason[$blockedReason->value], "Unexpected tier for {$blockedReason->value}");
    }

    // 4. WorkState::Blocked с null, пустой строкой и неизвестным reason
    expect(FailurePolicy::tier(WorkState::Blocked, null, 'ignored'))->toBeNull()
        ->and(FailurePolicy::tier(WorkState::Blocked, '', 'ignored'))->toBeNull()
        ->and(FailurePolicy::tier(WorkState::Blocked, 'non_existent_reason', 'ignored'))->toBeNull();
});

test('FailurePolicy::action проверяет все ветки и приоритет ProviderResultUnknown над tier', function (string $code, ?string $tier, string $expected): void {
    expect(FailurePolicy::action($code, $tier))->toBe($expected);
})->with([
    'ProviderResultUnknown with null tier' => [BlockedReason::ProviderResultUnknown->value, null, 'Сверить квитанцию и оплату до повтора'],
    'ProviderResultUnknown overrides resource_limit' => [BlockedReason::ProviderResultUnknown->value, 'resource_limit', 'Сверить квитанцию и оплату до повтора'],
    'ProviderResultUnknown overrides structural' => [BlockedReason::ProviderResultUnknown->value, 'structural', 'Сверить квитанцию и оплату до повтора'],
    'ProviderResultUnknown overrides auto_retry_exhausted' => [BlockedReason::ProviderResultUnknown->value, 'auto_retry_exhausted', 'Сверить квитанцию и оплату до повтора'],
    'resource_limit overrides LeaseRecovery' => [DeferralReason::LeaseRecovery->value, 'resource_limit', 'Проверить размер файла, лимит памяти и минимальный фрагмент'],
    'structural overrides LeaseRecovery' => [DeferralReason::LeaseRecovery->value, 'structural', 'Проверить исходник, схему ответа и рецепт до повтора'],
    'auto_retry_exhausted overrides LeaseRecovery' => [DeferralReason::LeaseRecovery->value, 'auto_retry_exhausted', 'Устранить причину и повторить вручную'],
    'LeaseRecovery with null tier' => [DeferralReason::LeaseRecovery->value, null, 'Проверить завершение воркера и журнал памяти'],
    'default with unknown code and null tier' => ['dependency_unavailable', null, 'Проверить доступность зависимости и срок следующей попытки'],
    'default with unknown tier' => ['dependency_unavailable', 'other_tier', 'Проверить доступность зависимости и срок следующей попытки'],
]);

// ============================================================================
// SubjectLockResolver::requiresAnalysisStorageLocks() и ownerSubject()
// ============================================================================

test('SubjectLockResolver::requiresAnalysisStorageLocks проверяет все StageCode::cases()', function (): void {
    $resolver = new SubjectLockResolver;
    $storageLockedStages = [StageCode::Screening, StageCode::Extraction, StageCode::Publication];

    foreach (StageCode::cases() as $stage) {
        expect($resolver->requiresAnalysisStorageLocks($stage))
            ->toBe(in_array($stage, $storageLockedStages, true), "Stage {$stage->value}");
    }
});

test('SubjectLockResolver::ownerSubject возвращает owner subject для каждой стадии и бросает LogicException при отсутствии', function (): void {
    $resolver = new SubjectLockResolver;

    $allSubjects = [
        new LockedSubject(new SubjectKey(SubjectKind::Document, 10), 1, null),
        new LockedSubject(new SubjectKey(SubjectKind::CrawlBlock, F::id(1)), 1, 1),
        new LockedSubject(new SubjectKey(SubjectKind::Procurement, 11), 1, null),
        new LockedSubject(new SubjectKey(SubjectKind::DocumentVersion, 12), 1, null),
        new LockedSubject(new SubjectKey(SubjectKind::AnalysisRun, F::id(2)), 1, null),
        new LockedSubject(new SubjectKey(SubjectKind::AnalysisWindow, F::id(3)), 1, null),
    ];

    $expectedKinds = [
        StageCode::Listing->value => SubjectKind::CrawlBlock,
        StageCode::Detail->value => SubjectKind::Procurement,
        StageCode::StatusRefresh->value => SubjectKind::Procurement,
        StageCode::Download->value => SubjectKind::Document,
        StageCode::Prepare->value => SubjectKind::DocumentVersion,
        StageCode::Screening->value => SubjectKind::DocumentVersion,
        StageCode::Extraction->value => SubjectKind::AnalysisWindow,
        StageCode::Publication->value => SubjectKind::AnalysisRun,
    ];
    expect($expectedKinds)->toHaveCount(count(StageCode::cases()));

    foreach (StageCode::cases() as $stage) {
        $owner = $resolver->ownerSubject($stage, $allSubjects);
        expect($owner->subject->kind)->toBe($expectedKinds[$stage->value]);

        $withoutOwner = array_values(array_filter(
            $allSubjects,
            static fn (LockedSubject $s): bool => $s->subject->kind !== $expectedKinds[$stage->value],
        ));
        expect(fn (): LockedSubject => $resolver->ownerSubject($stage, $withoutOwner))
            ->toThrow(LogicException::class, 'Stage owner subject must be locked: '.$stage->value);
    }

    // DocumentExtractionInput меняет owner subject стадии Extraction с AnalysisWindow на AnalysisRun
    $docExtraction = new DocumentExtractionInput(F::id(2), F::hash());
    expect($resolver->ownerSubject(StageCode::Extraction, $allSubjects, $docExtraction)->subject->kind)
        ->toBe(SubjectKind::AnalysisRun);
});

// ============================================================================
// SubjectLockResolver::subjects()
// ============================================================================

test('SubjectLockResolver::subjects строит ключи для всех подклассов WorkInput и валидирует обязательные ancestors', function (): void {
    $resolver = new SubjectLockResolver;

    expect($resolver->subjects(new ListingInput(F::id(1), F::hash(), F::hash(), 'v1', 1)))
        ->toEqual([new SubjectKey(SubjectKind::CrawlBlock, F::id(1))]);

    expect($resolver->subjects(new DetailInput(15, F::id(2), 1, F::hash(), F::hash(), 'v1')))
        ->toEqual([new SubjectKey(SubjectKind::Procurement, 15)]);

    expect($resolver->subjects(new StatusRefreshInput(16, 2, F::hash(), 'v1')))
        ->toEqual([new SubjectKey(SubjectKind::Procurement, 16)]);

    expect($resolver->subjects(new DownloadInput(17, F::id(3), 1, F::hash())))
        ->toEqual([new SubjectKey(SubjectKind::Document, 17)]);

    $prepare = new PrepareInput(21, F::hash());
    expect($resolver->subjects($prepare, documentId: 18))
        ->toEqual([new SubjectKey(SubjectKind::Document, 18), new SubjectKey(SubjectKind::DocumentVersion, 21)]);
    expect(fn (): array => $resolver->subjects($prepare))
        ->toThrow(InvalidArgumentException::class, 'Preloaded document ancestor required.');

    $screening = new ScreeningInput(22, F::hash(), F::hash());
    expect($resolver->subjects($screening, documentId: 19))
        ->toEqual([new SubjectKey(SubjectKind::Document, 19), new SubjectKey(SubjectKind::DocumentVersion, 22)]);
    expect(fn (): array => $resolver->subjects($screening))
        ->toThrow(InvalidArgumentException::class, 'Preloaded document ancestor required.');

    $analysisWithWindow = new AnalysisSubjects(10, 20, F::id(5), F::id(6));
    $analysisWithoutWindow = new AnalysisSubjects(10, 20, F::id(5), null);
    $expectedWithWindow = [
        new SubjectKey(SubjectKind::Document, 10),
        new SubjectKey(SubjectKind::DocumentVersion, 20),
        new SubjectKey(SubjectKind::AnalysisRun, F::id(5)),
        new SubjectKey(SubjectKind::AnalysisWindow, F::id(6)),
    ];
    $expectedWithoutWindow = [
        new SubjectKey(SubjectKind::Document, 10),
        new SubjectKey(SubjectKind::DocumentVersion, 20),
        new SubjectKey(SubjectKind::AnalysisRun, F::id(5)),
    ];

    foreach ([
        new ExtractionWindowInput(F::id(5), 'win-1', F::hash()),
        new DocumentExtractionInput(F::id(5), F::hash()),
        new PublicationInput(F::id(5), F::hash(), 5),
    ] as $analysisInput) {
        expect($resolver->subjects($analysisInput, analysis: $analysisWithWindow))->toEqual($expectedWithWindow)
            ->and($resolver->subjects($analysisInput, analysis: $analysisWithoutWindow))->toEqual($expectedWithoutWindow);
        expect(fn (): array => $resolver->subjects($analysisInput))
            ->toThrow(InvalidArgumentException::class, 'Preloaded analysis ancestors required.');
    }

    $unsupported = new class implements WorkInput
    {
        public function stage(): StageCode
        {
            return StageCode::Listing;
        }
    };
    expect(fn (): array => $resolver->subjects($unsupported))
        ->toThrow(InvalidArgumentException::class, 'Stage is not schema-supported by the current baseline: listing');
});

// ============================================================================
// SubjectLockResolver::inputInvalidated()
// ============================================================================

test('SubjectLockResolver::inputInvalidated изолированно проверяет каждое условие для analysis inputs', function (): void {
    $resolver = new SubjectLockResolver;
    $runId = F::id(100);
    $recipe = ContentHash::of('recipe-v1');
    $otherRecipe = ContentHash::of('recipe-v2');

    $analysisInputs = [
        'ExtractionWindowInput' => new ExtractionWindowInput($runId, 'w1', new ContentHash($recipe->hex)),
        'DocumentExtractionInput' => new DocumentExtractionInput($runId, new ContentHash($recipe->hex)),
        'PublicationInput' => new PublicationInput($runId, new ContentHash($recipe->hex), resultGeneration: 5),
    ];

    foreach ($analysisInputs as $name => $input) {
        // 1. Валидный Default run (отдельные экземпляры ProcessUuid и ContentHash с тем же значением проверяют != вместо !==)
        $validDefault = makeAnalysisLockedMap(runId: $runId, runHeadGeneration: 5, runRecipeHash: new ContentHash($recipe->hex));
        expect($resolver->inputInvalidated($input, 1, $validDefault))->toBeFalse("{$name} valid default");

        // 2. Валидный Candidate run не требует совпадения analysisGeneration и currentAnalysisRunId у DocumentVersion
        $validCandidate = makeAnalysisLockedMap(
            runId: $runId,
            runHeadGeneration: 5,
            expectedAnalysisGeneration: 7,
            versionAnalysisGeneration: 99,
            versionCurrentRunId: F::id(999),
            runRecipeHash: new ContentHash($recipe->hex),
            runRole: AnalysisRunRole::Candidate,
        );
        expect($resolver->inputInvalidated($input, 1, $validCandidate))->toBeFalse("{$name} valid candidate");

        // 3. Отсутствует AnalysisRun в $locked -> LogicException
        expect(fn (): bool => $resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, includeRun: false)))
            ->toThrow(LogicException::class, 'Analysis run must be locked.');

        // 4. Отсутствует Document -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, includeDocument: false)))
            ->toBeTrue("{$name} missing document");

        // 5. Отсутствует DocumentVersion -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, includeVersion: false)))
            ->toBeTrue("{$name} missing version");

        // 6. Не совпадает currentDocumentVersionId -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, documentCurrentVersionId: 21)))
            ->toBeTrue("{$name} mismatched currentDocumentVersionId");

        // 7. Не совпадает document->headGeneration !== expectedDocumentHeadGeneration -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, documentHeadGeneration: 4, expectedDocumentHeadGeneration: 3)))
            ->toBeTrue("{$name} mismatched headGeneration");

        // 8. Default: не совпадает analysisGeneration !== expectedAnalysisGeneration -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, expectedAnalysisGeneration: 7, versionAnalysisGeneration: 8)))
            ->toBeTrue("{$name} mismatched analysisGeneration");

        // 9. Default: не совпадает currentAnalysisRunId != input->analysisRunId -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, versionCurrentRunId: F::id(101))))
            ->toBeTrue("{$name} mismatched currentAnalysisRunId");

        // 10. Не совпадает recipeHash != input->recipeHash -> true
        expect($resolver->inputInvalidated($input, 1, makeAnalysisLockedMap(runId: $runId, runRecipeHash: $otherRecipe)))
            ->toBeTrue("{$name} mismatched recipeHash");

        // 11. PublicationInput: resultGeneration !== run->headGeneration -> true; для ExtractionWindow/DocumentExtraction невалидации нет
        $headChanged = makeAnalysisLockedMap(runId: $runId, runHeadGeneration: 6);
        expect($resolver->inputInvalidated($input, 1, $headChanged))
            ->toBe($input instanceof PublicationInput, "{$name} run headGeneration mismatch");
    }
});

test('SubjectLockResolver::inputInvalidated изолированно проверяет PrepareInput и ScreeningInput', function (): void {
    $resolver = new SubjectLockResolver;

    // PrepareInput
    $prepare = new PrepareInput(20, F::hash());
    $validPrepare = makeScreeningLockedMap(documentId: 10, versionId: 20, documentCurrentVersionId: 20, documentHeadGeneration: 4);
    expect($resolver->inputInvalidated($prepare, 4, $validPrepare))->toBeFalse()
        ->and($resolver->inputInvalidated($prepare, 5, $validPrepare))->toBeTrue()
        ->and($resolver->inputInvalidated($prepare, 4, makeScreeningLockedMap(documentCurrentVersionId: 21, documentHeadGeneration: 4)))->toBeTrue();

    expect(fn (): bool => $resolver->inputInvalidated($prepare, 4, makeScreeningLockedMap(includeDocument: false)))
        ->toThrow(LogicException::class, 'Prepare/screening requires both locked document ancestors.');
    expect(fn (): bool => $resolver->inputInvalidated($prepare, 4, makeScreeningLockedMap(includeVersion: false)))
        ->toThrow(LogicException::class, 'Prepare/screening requires both locked document ancestors.');

    // ScreeningInput
    $repr = ContentHash::of('representation');
    $recipe = ContentHash::of('screening-recipe');
    $screening = new ScreeningInput(20, new ContentHash($repr->hex), new ContentHash($recipe->hex));

    expect(fn (): bool => $resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(includeDocument: false)))
        ->toThrow(LogicException::class, 'Prepare/screening requires both locked document ancestors.');
    expect(fn (): bool => $resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(includeVersion: false)))
        ->toThrow(LogicException::class, 'Prepare/screening requires both locked document ancestors.');

    // Валидный случай
    expect($resolver->inputInvalidated($screening, 9, makeScreeningLockedMap()))->toBeFalse();

    // 1. currentDocumentVersionId !== documentVersionId
    expect($resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(documentCurrentVersionId: 21)))->toBeTrue();
    // 2. version->analysisGeneration !== inputRevision
    expect($resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(versionAnalysisGeneration: 10)))->toBeTrue();
    // 3. document->headGeneration !== version->expectedDocumentHeadGeneration
    expect($resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(documentHeadGeneration: 5, versionExpectedDocHead: 4)))->toBeTrue();
    // 4. version->currentAnalysisRecipeHash != screeningRecipeHash
    expect($resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(recipeHash: ContentHash::of('other-recipe'))))->toBeTrue();
    // 5. version->currentAnalysisRepresentationHash != representationHash
    expect($resolver->inputInvalidated($screening, 9, makeScreeningLockedMap(representationHash: ContentHash::of('other-repr'))))->toBeTrue();
});

test('SubjectLockResolver::inputInvalidated проверяет ListingInput, DetailInput, DownloadInput и StatusRefreshInput', function (): void {
    $resolver = new SubjectLockResolver;

    // ListingInput
    $listing = new ListingInput(F::id(1), F::hash(), F::hash(), 'v1', 1);
    $listingKey = (new SubjectKey(SubjectKind::CrawlBlock, F::id(1)))->key();
    expect($resolver->inputInvalidated($listing, 3, [$listingKey => new LockedSubject(new SubjectKey(SubjectKind::CrawlBlock, F::id(1)), 1, 3)]))->toBeFalse()
        ->and($resolver->inputInvalidated($listing, 3, [$listingKey => new LockedSubject(new SubjectKey(SubjectKind::CrawlBlock, F::id(1)), 1, 4)]))->toBeTrue();
    expect(fn (): bool => $resolver->inputInvalidated($listing, 3, []))
        ->toThrow(LogicException::class, 'Owner subject must be locked before invalidation check.');

    // DetailInput
    $detail = new DetailInput(15, F::id(2), 7, F::hash(), F::hash(), 'v1');
    $procKey = (new SubjectKey(SubjectKind::Procurement, 15))->key();
    expect($resolver->inputInvalidated($detail, 1, [$procKey => new LockedSubject(new SubjectKey(SubjectKind::Procurement, 15), 7, null)]))->toBeFalse()
        ->and($resolver->inputInvalidated($detail, 1, [$procKey => new LockedSubject(new SubjectKey(SubjectKind::Procurement, 15), 8, null)]))->toBeTrue();
    expect(fn (): bool => $resolver->inputInvalidated($detail, 1, []))
        ->toThrow(LogicException::class, 'Owner subject must be locked before invalidation check.');

    // DownloadInput
    $download = new DownloadInput(17, F::id(3), 5, F::hash());
    $docKey = (new SubjectKey(SubjectKind::Document, 17))->key();
    expect($resolver->inputInvalidated($download, 1, [$docKey => new LockedSubject(new SubjectKey(SubjectKind::Document, 17), 5, null)]))->toBeFalse()
        ->and($resolver->inputInvalidated($download, 1, [$docKey => new LockedSubject(new SubjectKey(SubjectKind::Document, 17), 6, null)]))->toBeTrue();
    expect(fn (): bool => $resolver->inputInvalidated($download, 1, []))
        ->toThrow(LogicException::class, 'Owner subject must be locked before invalidation check.');

    // StatusRefreshInput -> всегда false при заблокированном owner subject
    $statusRefresh = new StatusRefreshInput(15, 2, F::hash(), 'v1');
    expect($resolver->inputInvalidated($statusRefresh, 99, [$procKey => new LockedSubject(new SubjectKey(SubjectKind::Procurement, 15), 42, 42)]))->toBeFalse();
    expect(fn (): bool => $resolver->inputInvalidated($statusRefresh, 99, []))
        ->toThrow(LogicException::class, 'Owner subject must be locked before invalidation check.');
});
