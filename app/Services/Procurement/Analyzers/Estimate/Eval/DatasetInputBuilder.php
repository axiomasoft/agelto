<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval;

use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use App\Dto\Procurement\Analyzers\Estimate\RowsChunkResponse;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Document\RepresentationStoreRepository;
use ControLlm\Application\Prompts\PromptComposer;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Storage\FileLocationResolver;
use Illuminate\Support\Facades\Storage;

/**
 * Единый строитель входа `estimate:dataset:export` — ОДИН носитель для SFT и DPO:
 * вторая копия сборки `user`-турна разъехалась бы с первой при первой правке (`plan-protocol` §3).
 * `composePrompt` вызывается ВЫЗЫВАЮЩИМ (`DatasetExporter`) РОВНО один раз на прогон — системная
 * часть детерминирована и не зависит от строки, `ComposedPrompt` пересчитывать на каждую запись
 * незачем (implicit-cache префикс, `PromptComposer` докблок). `resolveInput` кладёт в `user`-
 * содержимое ФАКТИЧЕСКИЙ текст представления (`prc_document_representations`), а не ссылку на
 * документ.
 */
final readonly class DatasetInputBuilder
{
    public function __construct(
        private PromptComposer $prompts,
        private RepresentationStoreRepository $representations,
        private FileLocationResolver $locationResolver,
    ) {}

    public function composePrompt(): ComposedPrompt
    {
        return $this->prompts->compose(
            EstimatePromptStep::ExtractionRows,
            [RowsChunkResponse::class],
        );
    }

    /**
     * @return array{representation_kind: RepresentationKind, text: string}|array{skip: string}
     */
    public function resolveInput(?DocumentVersion $version): array
    {
        if ($version === null) {
            return ['skip' => 'no_textual_representation'];
        }

        $resolved = $this->resolveTextual($version);

        if (is_string($resolved)) {
            return ['skip' => $resolved];
        }

        [$kind, $text] = $resolved;
        $text = (new UntrustedDocumentSanitizer)->sanitize($text);

        if (trim($text) === '') {
            return ['skip' => 'missing_representation_blob'];
        }

        $configuredLimit = config('ai.dataset_export.max_input_chars');
        $maxInputChars = is_int($configuredLimit) || is_float($configuredLimit) || is_string($configuredLimit)
            ? (int) $configuredLimit
            : 0;

        if ($maxInputChars > 0 && mb_strlen($text) > $maxInputChars) {
            return ['skip' => 'input_too_large'];
        }

        return ['representation_kind' => $kind, 'text' => $text];
    }

    public function userTurn(string $text, ?int $ordinal, ?string $estimateNumber): string
    {
        $label = $estimateNumber !== null ? " №{$estimateNumber}" : ($ordinal !== null ? " #{$ordinal}" : '');
        $text = (new UntrustedDocumentSanitizer)->sanitize($text);

        return "Извлеки все строки сметы{$label} из документа ниже.\n\n---\n\n{$text}";
    }

    /**
     * Первое существующее ТЕКСТОВОЕ (`mime` начинается на `text/`) представление версии по
     * приоритету `config('ai.dataset_export.representation_priority')`. `structured_xml` исключён
     * ЯВНО (в проде НЕ уходит в LLM целиком — обучение на нём учит неиспользуемому навыку),
     * остальные бинарные kind'ы отсекаются построением фильтра `text/`.
     * Никогда не возвращает пустую строку при отсутствующем/битом блобе в хранилище.
     *
     * @return array{0: RepresentationKind, 1: string}|string
     */
    private function resolveTextual(DocumentVersion $version): array|string
    {
        $configuredPriority = config('ai.dataset_export.representation_priority');
        $sawTextualCandidate = false;

        foreach (is_array($configuredPriority) ? $configuredPriority : [] as $kindValue) {
            if (! is_string($kindValue)) {
                continue;
            }

            $kind = RepresentationKind::tryFrom($kindValue);

            if ($kind === null || $kind === RepresentationKind::StructuredXml) {
                continue;
            }

            $representation = $this->representations->find($version, $kind);

            if ($representation === null || ! str_starts_with($representation->mime, 'text/')) {
                continue;
            }

            $sawTextualCandidate = true;
            $location = $this->locationResolver->forRepresentation($representation);
            $disk = Storage::disk($location->disk);

            try {
                if (! $disk->exists($location->path)) {
                    continue;
                }

                $rawText = $disk->get($location->path);
            } catch (\Throwable) {
                continue;
            }

            if (! is_string($rawText) || trim($rawText) === '') {
                continue;
            }

            return [$kind, $rawText];
        }

        return $sawTextualCandidate ? 'missing_representation_blob' : 'no_textual_representation';
    }
}
