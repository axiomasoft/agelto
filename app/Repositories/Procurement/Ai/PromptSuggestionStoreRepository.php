<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Models\Procurement\Ai\Correction;
use App\Models\Procurement\Ai\PromptSuggestion;
use ControLlm\Domain\Enums\DocumentTypeScope;
use InvalidArgumentException;

/**
 * Единственная точка персистентности `prc_ai_prompt_suggestions` — `PromptCritic` решает,
 * какие атрибуты писать при создании, `PromptSuggestionDecider` — при решении человека,
 * `PromptPatchApplier` — при применении.
 */
final readonly class PromptSuggestionStoreRepository
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): PromptSuggestion
    {
        $documentType = $attributes['document_type'] ?? null;
        if ($documentType instanceof AiDocumentType || $documentType instanceof DocumentTypeScope) {
            $documentType = $documentType->value;
        }

        if (! is_string($documentType)
            || (AiDocumentType::tryFrom($documentType) === null && DocumentTypeScope::tryFrom($documentType) === null)) {
            throw new InvalidArgumentException('Invalid prompt suggestion document_type.');
        }

        $attributes['document_type'] = $documentType;

        return PromptSuggestion::query()->create($attributes);
    }

    /**
     * Решение человека: статус + аудит (кто, когда, почему) пишутся ОДНОЙ операцией — разнести их
     * значит допустить запись со статусом без автора. Файла промта не касается: патч применяет
     * `ai:prompts:apply`.
     */
    public function markDecided(
        PromptSuggestion $suggestion,
        PromptSuggestionStatus $status,
        int $decidedBy,
        ?string $note,
    ): PromptSuggestion {
        $suggestion->update([
            'status' => $status,
            'decided_by' => $decidedBy,
            'decided_at' => now(),
            'decision_note' => $note,
        ]);

        return $suggestion->refresh();
    }

    /**
     * `$appliedVersion` — `null` для `correction_hint` (применение не бампает файл промта).
     */
    public function markApplied(PromptSuggestion $suggestion, ?int $appliedVersion): PromptSuggestion
    {
        $suggestion->update([
            'status' => PromptSuggestionStatus::Applied,
            'applied_at' => now(),
            'applied_version' => $appliedVersion,
        ]);

        return $suggestion->refresh();
    }

    public function createHint(PromptSuggestion $suggestion): void
    {
        Correction::query()->create([
            'analysis_id' => $suggestion->analysis_id,
            'document_type' => $suggestion->document_type,
            'reason' => CorrectionReason::Other,
            'content' => $suggestion->rationale,
            'hint' => $suggestion->hint,
            'is_reusable' => true,
            'created_by' => $suggestion->decided_by,
        ]);
    }
}
