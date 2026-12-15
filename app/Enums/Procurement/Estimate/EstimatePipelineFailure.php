<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Estimate;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;

/**
 * Типизированные отказы узла `estimate` (нативные парсеры, планирование, извлечение, публикация).
 */
enum EstimatePipelineFailure: string implements ClassifiedFailure
{
    case ExtractionIncomplete = 'extraction_incomplete';
    case ChunkConflict = 'chunk_conflict';
    case SemanticReviewRequired = 'semantic_review_required';
    case DocumentQuality = 'document_quality';
    case InvalidRecipeConfiguration = 'invalid_recipe_configuration';
    case PreparationRecipeMismatch = 'preparation_recipe_mismatch';
    case SourcePlanInvalid = 'source_plan_invalid';

    case EmptyRepresentation = 'empty_representation';
    case InvalidNativeJson = 'invalid_native_json';
    case UnsupportedNativeTool = 'unsupported_native_tool';
    case ContractValidationFailed = 'contract_validation_failed';
    case InvalidGsfxPayload = 'invalid_gsfx_payload';
    case EmptyNativeItems = 'empty_native_items';
    case UnrecognizedGgeSchema = 'unrecognized_gge_schema';
    case ExplanatoryNoteNotEstimate = 'explanatory_note_not_estimate';
    case LegacyGgeSummaryWithoutHierarchy = 'legacy_gge_summary_without_hierarchy';
    case NotStructuredXml = 'not_structured_xml';
    case NativeParseFallback = 'native_parse_fallback';

    public function node(): FailureNode
    {
        return FailureNode::Estimate;
    }

    public function recovery(): FailureRecovery
    {
        return match ($this) {
            self::ExtractionIncomplete,
            self::ChunkConflict,
            self::SemanticReviewRequired,
            self::InvalidRecipeConfiguration,
            self::PreparationRecipeMismatch,
            self::SourcePlanInvalid,
            self::InvalidNativeJson,
            self::UnsupportedNativeTool,
            self::ContractValidationFailed,
            self::UnrecognizedGgeSchema => FailureRecovery::Escalate,

            self::DocumentQuality,
            self::EmptyRepresentation,
            self::InvalidGsfxPayload,
            self::EmptyNativeItems,
            self::ExplanatoryNoteNotEstimate,
            self::LegacyGgeSummaryWithoutHierarchy,
            self::NotStructuredXml,
            self::NativeParseFallback => FailureRecovery::Permanent,
        };
    }

    public static function fromNativeReasonCode(string $reasonCode): self
    {
        return match ($reasonCode) {
            'empty_representation' => self::EmptyRepresentation,
            'invalid_native_json' => self::InvalidNativeJson,
            'unsupported_native_tool' => self::UnsupportedNativeTool,
            'contract_validation_failed' => self::ContractValidationFailed,
            'invalid_gsfx_payload' => self::InvalidGsfxPayload,
            'empty_native_items' => self::EmptyNativeItems,
            'unrecognized_gge_schema' => self::UnrecognizedGgeSchema,
            'explanatory_note_not_estimate' => self::ExplanatoryNoteNotEstimate,
            'legacy_gge_summary_without_hierarchy' => self::LegacyGgeSummaryWithoutHierarchy,
            'not_structured_xml' => self::NotStructuredXml,
            default => self::NativeParseFallback,
        };
    }

    public static function fromProcessReason(string $code): ?self
    {
        return match ($code) {
            'extraction_incomplete' => self::ExtractionIncomplete,
            'chunk_conflict' => self::ChunkConflict,
            'semantic_review_required' => self::SemanticReviewRequired,
            'preparation_recipe_mismatch' => self::PreparationRecipeMismatch,
            default => null,
        };
    }
}
