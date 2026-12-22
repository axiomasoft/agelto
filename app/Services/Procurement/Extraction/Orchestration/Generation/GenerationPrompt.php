<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Errors\OperationDenied;

final readonly class GenerationPrompt
{
    public function __construct(
        private AnalysisRepresentation $representation,
        private ?ScreeningPreviewBuilder $previewBuilder,
    ) {}

    private function prependReadOnlyContextPage(string $fullText, int $contextPage, string $coverage, string $targetAnchored): string
    {
        if ($contextPage < 0) {
            return $targetAnchored;
        }

        try {
            $contextAnchored = $this->representation->anchored(
                text: $fullText,
                range: new PageRange($contextPage, $contextPage + 1),
                coverage: $coverage,
            );
        } catch (\Throwable) {
            return $targetAnchored;
        }

        if ($contextAnchored === '') {
            return $targetAnchored;
        }

        return "[READ-ONLY CONTEXT PAGE {$contextPage} — ONLY for closing split boundary rows and inheriting section_header/work_type_name; DO NOT extract target rows from this page]\n"
            .$contextAnchored
            ."[TARGET WINDOW PAGES]\n"
            .$targetAnchored;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function resolveTargetRange(AnalysisRunSnapshot $run, TaskPurpose $purpose, array $fields): RowRange|PageRange|PositionRange|null
    {
        if ($run->source === null) {
            $range = $fields['range'] ?? null;
            if (! is_array($range)) {
                return null;
            }
            if (! is_int($range['start'] ?? null) || ! is_int($range['end'] ?? null)) {
                throw new OperationDenied('analysis_range_codec_drift');
            }

            return ($range['unit'] ?? null) === 'page'
                ? new PageRange(start: $range['start'], end: $range['end'])
                : new RowRange(start: $range['start'], end: $range['end']);
        }
        $range = match ($purpose) {
            TaskPurpose::Discovery => $fields['range'] ?? null,
            TaskPurpose::Rows, TaskPurpose::Repair => $fields['range'] ?? $fields['context_range'] ?? null,
            default => null,
        };
        if ($range === null) {
            return null;
        }
        if (! is_array($range) || ! is_int($range['start'] ?? null) || ! is_int($range['end'] ?? null)) {
            throw new OperationDenied('analysis_range_codec_drift');
        }

        if (($range['unit'] ?? null) === 'position') {
            return new PositionRange($range['start'], $range['end']);
        }

        return ($range['unit'] ?? null) === 'page'
            ? new PageRange(start: $range['start'], end: $range['end'])
            : new RowRange(start: $range['start'], end: $range['end']);
    }

    /** @param array<string, mixed> $fields */
    public function compose(
        AnalysisRunSnapshot $run,
        ExecutionContext $context,
        TaskPurpose $purpose,
        RowRange|PageRange|PositionRange|null $targetRange,
        bool $isolated,
        array $fields,
        int $ordinal,
    ): string {
        if ($purpose === TaskPurpose::ExtractTechSpecProposal) {
            $fragments = is_array($fields['fragments'] ?? null) ? $fields['fragments'] : [];
            $lines = [];
            foreach ($fragments as $fragment) {
                if (! is_array($fragment)) {
                    continue;
                }
                $id = is_string($fragment['id'] ?? null) ? $fragment['id'] : '';
                $kind = is_string($fragment['kind'] ?? null) ? $fragment['kind'] : 'body';
                $contextMark = ($fragment['is_context_only'] ?? false) === true ? ' context_only=true' : '';
                $body = is_string($fragment['text'] ?? null) ? $fragment['text'] : '';
                if ($id !== '' && $body !== '') {
                    $lines[] = "[fragment:{$id} kind={$kind}{$contextMark}]\n{$body}";
                }
            }
            $text = $lines !== []
                ? implode("\n\n", $lines)
                : $this->representation->text(run: $run, context: $context);
            $metaFields = $fields;
            unset($metaFields['fragments']);
            $token = substr(hash('sha256', $run->recipe->hash->hex.':'.$run->representationHash->hex), 0, 12);
            $document = (new UntrustedDocumentSanitizer)->wrap(text: $text, delimiterToken: $token);

            return $document."\n\n".CanonicalJson::encode([...$metaFields, 'semantic_reask_ordinal' => $ordinal]);
        }
        if ($purpose === TaskPurpose::Screening) {
            $text = ($this->previewBuilder ?? new ScreeningPreviewBuilder($this->representation))->buildForRun($run, $context, secondOpinion: ($fields['second_opinion'] ?? false) === true);
        } elseif ($purpose === TaskPurpose::ColumnMapper) {
            $text = (new HybridExcelTrack($this->representation))->buildMapperPreviewForRun($run, $context);
        } else {
            $text = $this->representation->text(run: $run, context: $context);
            if ($run->source !== null) {
                $coverage = $this->representation->coverage(run: $run);
                $anchoredTarget = match (true) {
                    $targetRange instanceof PositionRange => $this->representation->positionSlice($text, $coverage, $run->source, $targetRange),
                    $targetRange instanceof RowRange => $this->representation->gridSlice($text, $run->source, $targetRange),
                    default => $this->representation->anchored(
                        text: $text,
                        range: $targetRange instanceof PageRange ? $targetRange : null,
                        coverage: $coverage,
                        size: $run->source->logicalPageLines,
                    ),
                };
                $text = ! $isolated && $purpose === TaskPurpose::Rows && $targetRange instanceof PageRange && $targetRange->start > 0
                    ? $this->prependReadOnlyContextPage($text, $targetRange->start - 1, $coverage, $anchoredTarget)
                    : $anchoredTarget;
            }
        }
        $token = substr(hash('sha256', $run->recipe->hash->hex.':'.$run->representationHash->hex), 0, 12);
        $document = (new UntrustedDocumentSanitizer)->wrap(text: $text, delimiterToken: $token);
        $user = $document."\n\n".CanonicalJson::encode([...$fields, 'semantic_reask_ordinal' => $ordinal]);
        if ($targetRange instanceof PositionRange) {
            $user .= "\nИзвлеки только позиции целевого диапазона [pos:k] и их итоги. read_only — только контекст. Используй source_anchor page:P:line:L и row_index из строки позиции. covered_pages — индексы страниц среза. Общие итоги не обязательны.";
        }

        return $user;
    }
}
