<?php

declare(strict_types=1);

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Enums\Procurement\Ai\LlmFailure;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Estimate\EstimatePipelineFailure;
use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Support\Process\FailureClassifier;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Domain\Enums\StructuredDisposition;

/** Общие инварианты всех типизированных отказов конвейера. */
test('каждый типизированный отказ имеет уникальный трассируемый код одного узла', function (): void {
    /** @var list<class-string<ClassifiedFailure>> $failures */
    $failures = [
        EisXmlParseFailure::class,
        DesktopTaskError::class,
        ArchiveViolation::class,
        DocKitFailure::class,
        LlmFailure::class,
        EstimatePipelineFailure::class,
    ];

    $codes = [];
    foreach ($failures as $enum) {
        $nodes = [];
        foreach ($enum::cases() as $case) {
            $code = FailureNode::code($case);
            expect($code)->toMatch('/^[a-z_]+\.[a-z0-9_]+$/')
                ->and($codes)->not->toHaveKey($code);
            $codes[$code] = true;
            $nodes[$case->node()->value] = true;
            $case->recovery();
        }
        expect($nodes)->toHaveCount(1);
    }
});

test('политика восстановления согласована по узлам конвейера', function (): void {
    expect(FailureNode::code(EisXmlParseFailure::Malformed))->toBe('crawl.malformed')
        ->and(EisXmlParseFailure::UnexpectedSchema->recovery())->toBe(FailureRecovery::Escalate)
        ->and(FailureNode::code(DesktopTaskError::MaxBytesExceeded))->toBe('desktop_worker.max_bytes_exceeded')
        ->and(FailureNode::code(ArchiveViolation::UnsafePath))->toBe('archive.unsafe_path')
        ->and(DocKitFailure::Timeout->recovery())->toBe(FailureRecovery::Retry)
        ->and(FailureNode::code(LlmFailure::ProviderUnavailable))->toBe('llm.provider_unavailable')
        ->and(FailureNode::code(EstimatePipelineFailure::ChunkConflict))->toBe('estimate.chunk_conflict')
        ->and(FailureRecovery::Permanent->retryable())->toBeFalse()
        ->and(FailureRecovery::Escalate->retryable())->toBeFalse()
        ->and(FailureRecovery::RetryAfterPause->retryable())->toBeTrue();
});

test('LlmFailure исчерпывающе покрывает ProviderSendDenial и StructuredDisposition', function (): void {
    $controlDenials = [
        ProviderSendDenial::Revoked,
        ProviderSendDenial::SliceExhausted,
        ProviderSendDenial::Paused,
        ProviderSendDenial::HandlerHold,
    ];

    foreach (ProviderSendDenial::cases() as $denial) {
        $failure = LlmFailure::fromProviderSendDenial($denial);
        if (in_array($denial, $controlDenials, true)) {
            expect($failure)->toBeNull();
        } else {
            expect($failure)->toBeInstanceOf(LlmFailure::class)
                ->and($failure->node())->toBe(FailureNode::Llm);
        }
    }

    foreach (StructuredDisposition::cases() as $disposition) {
        $terminal = LlmFailure::fromStructuredDisposition($disposition, willReask: false);
        $reask = LlmFailure::fromStructuredDisposition($disposition, willReask: true);

        if ($disposition === StructuredDisposition::Accepted) {
            expect($terminal)->toBeNull()->and($reask)->toBeNull();

            continue;
        }

        expect($terminal)->toBeInstanceOf(LlmFailure::class)
            ->and($reask)->toBeInstanceOf(LlmFailure::class);

        if (in_array($disposition, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true)) {
            expect($reask->recovery())->toBe(FailureRecovery::Retry)
                ->and($terminal->recovery())->not->toBe(FailureRecovery::Retry)
                ->and($reask)->not->toBe($terminal);
        }
    }
});

test('LlmFailure::fromOperationDeniedCode классифицирует все коды AnalysisSendPolicy и возвращает null для control-кодов', function (): void {
    foreach (['consumer_send_authority_revoked', 'consumer_authority_missing', 'slice_exhausted', 'paused', 'handler_hold'] as $controlCode) {
        expect(LlmFailure::fromOperationDeniedCode($controlCode))->toBeNull();
    }

    $classifiedCodes = [
        'provider_budget', 'pricing_or_period_expired', 'pricing_or_reservation_expired',
        'no_route', 'llm_all_routes_exhausted', 'rate_limit', 'provider_failover_retry',
        'account_cooldown', 'target_cooldown', 'capacity_wait', 'pool_busy', 'concurrent_job_limit',
        'provider_send_not_sent', 'provider_unavailable', 'route_unavailable', 'no_eligible_route', 'node_unavailable',
        'provider_file_processing', 'provider_upload_unavailable',
        'billing_group_balance_exhausted', 'account_balance_exhausted', 'account_spend_limit_exceeded',
        'context_length_exceeded', 'provider_result_unknown', 'invalid_receipt_capture',
        'ai_response_invalid', 'agenthub_upload_input_rejected', 'inline_pdf_memory_limit',
        'agenthub_upload_access_denied', 'agenthub_upload_attempts_exhausted', 'provider_error_review',
        'max_failover_hops_reached', 'policy_review', 'physical_attempt_budget_exhausted',
        'account_unknown_hold', 'account_exposure_hold', 'account_disabled', 'account_unavailable_remote',
        'account_unavailable', 'target_disabled', 'target_unavailable_remote', 'max_cost_per_document_exceeded',
        'repair_budget_exceeded',
    ];

    foreach ($classifiedCodes as $code) {
        expect(LlmFailure::fromOperationDeniedCode($code))->toBeInstanceOf(LlmFailure::class);
    }
});

test('NativeParseException::failure() маппит все 10 нативных кодов и fallback', function (): void {
    $expected = [
        'empty_representation' => EstimatePipelineFailure::EmptyRepresentation,
        'invalid_native_json' => EstimatePipelineFailure::InvalidNativeJson,
        'unsupported_native_tool' => EstimatePipelineFailure::UnsupportedNativeTool,
        'contract_validation_failed' => EstimatePipelineFailure::ContractValidationFailed,
        'invalid_gsfx_payload' => EstimatePipelineFailure::InvalidGsfxPayload,
        'empty_native_items' => EstimatePipelineFailure::EmptyNativeItems,
        'unrecognized_gge_schema' => EstimatePipelineFailure::UnrecognizedGgeSchema,
        'explanatory_note_not_estimate' => EstimatePipelineFailure::ExplanatoryNoteNotEstimate,
        'legacy_gge_summary_without_hierarchy' => EstimatePipelineFailure::LegacyGgeSummaryWithoutHierarchy,
        'not_structured_xml' => EstimatePipelineFailure::NotStructuredXml,
        'unexpected_future_code' => EstimatePipelineFailure::NativeParseFallback,
    ];

    foreach ($expected as $reasonCode => $failure) {
        $exception = new NativeParseException($reasonCode, 'test');
        expect($exception->failure())->toBe($failure)
            ->and($exception->failure()->node())->toBe(FailureNode::Estimate);
    }
});

test('FailureClassifier резолвит коды, отсекает неоднозначные причины и управляет Context', function (): void {
    expect(FailureClassifier::fromCode('llm.provider_unavailable'))->toBe(LlmFailure::ProviderUnavailable)
        ->and(FailureClassifier::fromCode('estimate.chunk_conflict'))->toBe(EstimatePipelineFailure::ChunkConflict)
        ->and(FailureClassifier::fromCode('prepare.timeout'))->toBe(DocKitFailure::Timeout)
        ->and(FailureClassifier::fromCode('archive.unsafe_path'))->toBe(ArchiveViolation::UnsafePath)
        ->and(FailureClassifier::fromCode('desktop_worker.http_404'))->toBe(DesktopTaskError::Http404)
        ->and(FailureClassifier::fromCode('crawl.malformed'))->toBeNull()
        ->and(FailureClassifier::fromCode('no_dot'))->toBeNull();

    expect(FailureClassifier::fromUnambiguousProcessReason('provider_unavailable'))->toBe(LlmFailure::ProviderUnavailable)
        ->and(FailureClassifier::fromUnambiguousProcessReason('chunk_conflict'))->toBe(EstimatePipelineFailure::ChunkConflict);

    foreach (['no_route', 'rate_limit', 'capacity_wait', 'policy_review', 'document_quality', 'invalid_recipe_configuration'] as $ambiguous) {
        expect(FailureClassifier::fromUnambiguousProcessReason($ambiguous))->toBeNull();
    }

    FailureClassifier::clear();
    expect(FailureClassifier::current())->toBeNull()
        ->and(FailureClassifier::resolveForAttempt('no_route'))->toBeNull()
        ->and(FailureClassifier::resolveForAttempt('provider_unavailable'))->toBe([
            'failure_code' => 'llm.provider_unavailable',
            'failure_node' => 'llm',
            'failure_recovery' => 'retry',
        ]);

    $recorded = FailureClassifier::record(LlmFailure::NoRoute);
    expect($recorded)->toBe([
        'failure_code' => 'llm.no_route',
        'failure_node' => 'llm',
        'failure_recovery' => 'retry_after_pause',
    ])
        ->and(FailureClassifier::current())->toBe($recorded)
        ->and(FailureClassifier::resolveForAttempt('no_route'))->toBe($recorded);

    FailureClassifier::clear();
    expect(FailureClassifier::current())->toBeNull();
});
