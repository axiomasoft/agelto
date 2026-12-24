<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Batch\DirectBatchError;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Ai\Execution\InteractionScope;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Dto\Procurement\Process\Execution\OutboxQuarantineCode;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderCallOutcome;
use App\Enums\Cleanup\CleanupHandlerStatus;
use App\Enums\Cleanup\CleanupReason;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\ControLlm\Billing\AgeltoSpendScopeResolver;
use App\Services\Procurement\Document\Admission\BlockRegistry;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use ControLlm\Errors\OperationDenied;
use Illuminate\Validation\ValidationException;

test('режим очистки и результат обработчика сохраняют скалярный контракт', function (): void {
    $values = ['enabled' => true, 'retention_mode' => 'ttl', 'ttl_hours' => 0, 'interval_minutes' => 1, 'batch_limit' => 1];
    expect(CleanupPolicy::from($values)->toArray())->toBe($values)
        ->and(CleanupPolicy::from(['retention_mode' => 'disabled'] + $values)->active())->toBeFalse()
        ->and(fn () => CleanupPolicy::from(['retention_mode' => 'TTL'] + $values))->toThrow(ValidationException::class)
        ->and((new CleanupResult)->status())->toBe('success')
        ->and(CleanupResult::skippedFor(CleanupReason::Busy)->handlerStatus())->toBe(CleanupHandlerStatus::Skipped)
        ->and((new CleanupResult(reason: 'legacy'))->reason)->toBe('legacy')
        ->and((new CleanupResult(failed: 1, reason: 'busy'))->status())->toBe('failed')
        ->and(BlockRegistry::classify('future_reason'))->toBe('active');
});

test('области управления сохраняют родителей, ручные когорты и исторические идентификаторы', function (): void {
    $policy = app(ProcessPolicy::class);
    foreach (StageCode::cases() as $stage) {
        $purpose = in_array($stage->value, ['listing', 'detail', 'status_refresh'], true) ? 'acquisition' : 'documents';
        foreach (['manual' => 'cohort:manual', 'platform:eis' => 'platform:eis'] as $cohort => $suffix) {
            $scopes = $policy->workScopes($stage, $cohort);
            expect(array_column($scopes, 'key'))->toBe(['system', $purpose, "$purpose:stage:$stage->value", "$purpose:$suffix"])
                ->and(array_column($scopes, 'parentKey'))->toBe([null, 'system', $purpose, $purpose])
                ->and($policy->cohortFromScopeKey($scopes[3]->key))->toBe($cohort);
        }
    }
    $monitoring = ControlScopeKey::monitoring()->definition();
    expect([$monitoring->key, $monitoring->parentKey, $monitoring->kind])->toBe(['monitoring', 'system', ScopeKind::Stage])
        ->and(StageCode::tryFrom('monitoring'))->toBeNull()
        ->and(ControlScopeKey::platform(ScopeKind::Acquisition, 12)->value)->toBe('acquisition:platform:12')
        ->and($policy->cohortFromScopeKey('acquisition:platform:12'))->toBe('platform:12')
        ->and($policy->cohortFromScopeKey('provider:gemini'))->toBeNull()
        ->and(ControlScopeKey::provider('custom.api')->value)->toBe('provider:custom.api')
        ->and(fn () => $policy->workScopes(StageCode::Detail, 'platform: BAD'))->toThrow(InvalidArgumentException::class);
});

test('внешние ключи сохраняют регистр, разделители и нули', function (): void {
    $resolver = new AgeltoSpendScopeResolver;
    $work = new WorkId(ProcessUuid::derived('interaction'));
    expect(DocumentSpendScope::forVersion(42)->value)->toBe('doc_ver:42')
        ->and($resolver->resolveScopeKey('doc_ver:00042'))->toBe('doc_ver:00042')
        ->and($resolver->resolveScopeKey('doc_ver:0'))->toBe('doc_ver:0')
        ->and($resolver->resolveScopeKey(0))->toBeNull()
        ->and($resolver->resolveScopeKey('doc_ver: 42'))->toBeNull()
        ->and($resolver->resolveScopeKey('DOC_VER:42'))->toBeNull()
        ->and(InteractionScope::work($work)->value)->toBe('work:'.$work->value->value)
        ->and(InteractionScope::screening()->value)->toBe('screening')
        ->and(InteractionScope::discovery()->value)->toBe('discovery')
        ->and(array_map(fn (TaskKind $kind) => $kind->consumerKey(), TaskKind::cases()))->toBe(['agelto:document', 'agelto:listing_csv', 'agelto:detail_part'])
        ->and(OutboxQuarantineCode::forMessage('route_missing', false)->value)->toBe('quarantined_route_missing')
        ->and(OutboxQuarantineCode::forMessage('schema_invalid', true)->value)->toBe('quarantined_projection_schema_invalid')
        ->and(DirectBatchError::rejected('x:Y')->value)->toBe('direct_batch_admission_rejected:x:Y')
        ->and(DirectBatchError::upload('http_429')->value)->toBe('upload_http_429');
});

test('исходы физического вызова сохраняют разные списки для повтора', function (): void {
    foreach ([null, 'pre_send_not_sent', 'not_dispatched', 'final_send_cas_denied', 'NOT_SENT', 'future'] as $unknown) {
        expect(ProviderCallOutcome::parse($unknown))->toBeNull();
    }
    foreach (['unknown', 'billed_error', 'success', 'not_sent', 'known_retryable_nonbillable', 'known_nonbillable_cache_miss'] as $value) {
        $call = ProviderCallOutcome::parse($value);
        expect($call->value)->toBe($value)
            ->and($call->nonBillableReceipt())->toBe(in_array($value, ['known_retryable_nonbillable', 'known_nonbillable_cache_miss'], true))
            ->and($call->permitsAsyncRetry())->toBe(in_array($value, ['known_retryable_nonbillable', 'not_sent'], true))
            ->and($call->notSentOrNonBillable())->toBe(in_array($value, ['known_retryable_nonbillable', 'known_nonbillable_cache_miss', 'not_sent'], true));
    }
});

test('отказы отправки сохраняют приоритет отзыва, задержки, частичного результата и блокировки', function (): void {
    $clock = Mockery::mock(ProcessClock::class);
    $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $clock->shouldReceive('dbNow')->andReturn(new DbInstant($now));
    $policy = new AnalysisSendPolicy($clock);
    $progress = new ExtractionProgress;
    foreach (['consumer_send_authority_revoked', 'consumer_authority_missing'] as $code) {
        expect(fn () => $policy->deniedOutcome(new OperationDenied($code), $progress))->toThrow(LeaseLost::class);
    }
    foreach ([
        'provider_budget' => ['provider_budget', 'pricing_or_period_expired', 'pricing_or_reservation_expired'],
        'no_route' => ['no_route', 'llm_all_routes_exhausted'],
        'rate_limit' => ['rate_limit'],
        'target_cooldown' => ['provider_failover_retry', 'account_cooldown', 'target_cooldown'],
        'capacity_wait' => ['capacity_wait', 'pool_busy', 'concurrent_job_limit', 'direct_batch_account_limit_reached'],
        'provider_unavailable' => ['provider_send_not_sent', 'provider_unavailable', 'route_unavailable', 'no_eligible_route', 'node_unavailable', 'provider_file_processing'],
        'provider_upload_unavailable' => ['provider_upload_unavailable'],
    ] as $reason => $codes) {
        foreach ($codes as $code) {
            $outcome = $policy->deniedOutcome(new OperationDenied($code), $progress);
            expect($outcome)->toBeInstanceOf(StageDeferred::class)
                ->and($outcome->reason->value)->toBe($reason)
                ->and($outcome->retryAt->value)->toEqual($now->modify('+30 seconds'));
        }
    }
    $immediate = $policy->deniedOutcome(new OperationDenied('rate_limit', retryAfterSeconds: -1), $progress);
    $partial = $policy->deniedOutcome(new OperationDenied('slice_exhausted'), $progress, 'rows');
    expect($immediate->retryAt->value)->toEqual($now)
        ->and($partial)->toBeInstanceOf(StagePartial::class)
        ->and($partial->checkpoint)->toBe($progress)
        ->and($partial->missing->values)->toBe(['rows']);
    foreach ([
        'paused' => ['paused'],
        'handler_hold' => ['handler_hold'],
        'ai_response_invalid' => ['ai_response_invalid'],
        'model_response_incomplete' => ['context_length_exceeded'],
        'provider_result_unknown' => ['provider_result_unknown', 'invalid_receipt_capture'],
        'document_quality' => ['agenthub_upload_input_rejected', 'inline_pdf_memory_limit', 'document_quality'],
        'policy_review' => [
            'agenthub_upload_attempts_exhausted', 'provider_error_review', 'max_failover_hops_reached', 'policy_review',
            'physical_attempt_budget_exhausted', 'account_unknown_hold', 'account_exposure_hold', 'billing_group_balance_exhausted',
            'account_balance_exhausted', 'account_spend_limit_exceeded', 'account_disabled', 'account_unavailable_remote',
            'account_unavailable', 'target_disabled', 'target_unavailable_remote', 'max_cost_per_document_exceeded', 'repair_budget_exceeded',
        ],
        'invalid_recipe_configuration' => ['agenthub_upload_access_denied', 'invalid_recipe_configuration', ' pool_busy ', 'FUTURE'],
    ] as $reason => $codes) {
        foreach ($codes as $code) {
            $outcome = $policy->deniedOutcome(new OperationDenied($code), $progress);
            expect($outcome)->toBeInstanceOf(StageBlocked::class)->and($outcome->reason->value)->toBe($reason);
        }
    }
});
