<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Diagnostics\AttemptFailureRepository;
use App\Services\Procurement\Process\Execution\ExecutionCorrelation;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Process\FailureClassifier;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

test('AttemptFailureRepository сохраняет failure_node, failure_code и failure_recovery из Context и однозначного fallback без домыслов для неоднозначных кодов', function (): void {
    $work = ExecutionFixtures::listingWork();
    $attemptId = LedgerFixtures::uuid();
    $input = LedgerFixtures::listingInput(
        new ProcessUuid((string) DB::table('prc_process_work')->where('id', $work->value->value)->value('crawl_block_id')),
        LedgerFixtures::hash('f-filter'),
        LedgerFixtures::hash('f-access'),
    );

    DB::insert(
        "INSERT INTO prc_process_attempts (id, work_id, generation, owner_token_fingerprint, handler_version, started_at, finished_at, terminal_kind, worker_host, worker_pid)
         VALUES (?, ?, 1, decode(?, 'hex'), 'fixture-listing/1', clock_timestamp(), clock_timestamp(), 'deferred', 'test-host', 123)",
        [$attemptId->value, $work->value->value, LedgerFixtures::hash('tok')->hex],
    );

    FailureClassifier::clear();

    try {
        // 1. Неоднозначный код без scoped Context не получает выдуманный узел.
        $ambiguous = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Deferred,
            'no_route',
            'no_route',
            $input,
        ));
        expect($ambiguous)->not->toHaveKey('failure_node')
            ->and($ambiguous)->not->toHaveKey('failure_code')
            ->and($ambiguous)->not->toHaveKey('failure_recovery');

        $ambiguousCtx = json_decode((string) DB::table('prc_process_attempts')->where('id', $attemptId->value)->value('failure_context'), true, flags: JSON_THROW_ON_ERROR);
        expect($ambiguousCtx)->not->toHaveKey('failure_node')
            ->and($ambiguousCtx)->not->toHaveKey('failure_code')
            ->and($ambiguousCtx)->not->toHaveKey('failure_recovery');

        // 2. Однозначный fallback для provider_unavailable -> llm.provider_unavailable.
        $llmFallback = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Deferred,
            'provider_unavailable',
            'provider_unavailable',
            $input,
        ));
        expect($llmFallback['failure_node'] ?? null)->toBe('llm')
            ->and($llmFallback['failure_code'] ?? null)->toBe('llm.provider_unavailable')
            ->and($llmFallback['failure_recovery'] ?? null)->toBe('retry');

        // 3. Однозначный fallback для chunk_conflict -> estimate.chunk_conflict.
        $estimateFallback = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Blocked,
            'chunk_conflict',
            'chunk_conflict',
            $input,
        ));
        expect($estimateFallback['failure_node'] ?? null)->toBe('estimate')
            ->and($estimateFallback['failure_code'] ?? null)->toBe('estimate.chunk_conflict')
            ->and($estimateFallback['failure_recovery'] ?? null)->toBe('escalate');

        $estimateCtx = json_decode((string) DB::table('prc_process_attempts')->where('id', $attemptId->value)->value('failure_context'), true, flags: JSON_THROW_ON_ERROR);
        expect($estimateCtx['failure_node'] ?? null)->toBe('estimate')
            ->and($estimateCtx['failure_code'] ?? null)->toBe('estimate.chunk_conflict')
            ->and($estimateCtx['failure_recovery'] ?? null)->toBe('escalate');

        // 4. Scoped Context перекрывает даже неоднозначный код (no_route -> llm.no_route) и архивную причину.
        FailureClassifier::record(LlmFailure::NoRoute);
        $fromContext = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Deferred,
            'no_route',
            'no_route',
            $input,
        ));
        expect($fromContext['failure_node'] ?? null)->toBe('llm')
            ->and($fromContext['failure_code'] ?? null)->toBe('llm.no_route')
            ->and($fromContext['failure_recovery'] ?? null)->toBe('retry_after_pause');

        FailureClassifier::record(ArchiveViolation::UnsafePath);
        $archiveFromContext = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Blocked,
            'document_quality',
            'document_quality',
            $input,
        ));
        expect($archiveFromContext['failure_node'] ?? null)->toBe('archive')
            ->and($archiveFromContext['failure_code'] ?? null)->toBe('archive.unsafe_path')
            ->and($archiveFromContext['failure_recovery'] ?? null)->toBe('permanent');
    } finally {
        FailureClassifier::clear();
    }
});

test('ExecutionCorrelation::scope очищает classified_failure* в finally и не протекает в следующий attempt', function (): void {
    FinalizeFixtures::authority([StageCode::Listing]);
    $work1 = ExecutionFixtures::listingWork();
    $work2 = ExecutionFixtures::listingWork();
    $lease1 = FinalizeFixtures::running($work1);
    $lease2 = FinalizeFixtures::running($work2);
    $correlation = app(ExecutionCorrelation::class);

    FailureClassifier::clear();

    $correlation->scope($lease1, static function (): void {
        FailureClassifier::record(LlmFailure::RateLimit);
        expect(FailureClassifier::current())->toBe([
            'failure_code' => 'llm.rate_limit',
            'failure_node' => 'llm',
            'failure_recovery' => 'retry_after_pause',
        ]);
    });

    foreach (FailureClassifier::CONTEXT_KEYS as $key) {
        expect(Context::has($key))->toBeFalse();
    }
    expect(FailureClassifier::current())->toBeNull();

    $correlation->scope($lease2, static function (): void {
        expect(FailureClassifier::current())->toBeNull()
            ->and(FailureClassifier::resolveForAttempt('no_route'))->toBeNull();
    });
});
