<?php

declare(strict_types=1);

namespace App\Services\Procurement\Tuning;

use App\Enums\Procurement\Ai\PromptSuggestionKind;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Models\Procurement\Ai\PromptSuggestion;
use App\Repositories\Procurement\Ai\PromptSuggestionStoreRepository;
use ControLlm\Application\Prompts\PromptCanonReader;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Применяет только предложение со status=approved. Prompt_patch обновляет канонический
 * файл через PromptCanonReader с повышением версии; correction_hint создаёт reusable
 * prc_ai_corrections. Одобрение остаётся обязательной отдельной операцией человека.
 */
final readonly class PromptPatchApplier
{
    public function __construct(
        private PromptSuggestionStoreRepository $suggestions,
        private PromptCanonReader $canon,
    ) {}

    public function apply(PromptSuggestion $suggestion): PromptSuggestion
    {
        if ($suggestion->status !== PromptSuggestionStatus::Approved) {
            throw new RuntimeException(
                "Предложение #{$suggestion->id} не в статусе approved (текущий: {$suggestion->status->value}) — применение отказано.",
            );
        }

        return match ($suggestion->kind) {
            PromptSuggestionKind::PromptPatch => $this->applyPatch($suggestion),
            PromptSuggestionKind::CorrectionHint => $this->applyHint($suggestion),
        };
    }

    private function applyPatch(PromptSuggestion $suggestion): PromptSuggestion
    {
        if ($suggestion->prompt_key === null || $suggestion->proposed_content === null) {
            throw new RuntimeException("Предложение #{$suggestion->id} типа prompt_patch без prompt_key/proposed_content — повреждённая запись.");
        }

        $path = $this->findFileByKey($suggestion->prompt_key);
        $currentVersion = $this->currentVersion($path);
        if ($suggestion->base_version !== null && $currentVersion !== $suggestion->base_version) {
            throw new RuntimeException(
                "Конфликт версии промта «{$suggestion->prompt_key}»: предложение основано на v{$suggestion->base_version}, текущая версия в файле v{$currentVersion}.",
            );
        }
        $newVersion = $currentVersion + 1;

        $this->rewriteFile($path, $suggestion->proposed_content, $newVersion);

        return $this->suggestions->markApplied($suggestion, $newVersion);
    }

    private function applyHint(PromptSuggestion $suggestion): PromptSuggestion
    {
        if ($suggestion->hint === null) {
            throw new RuntimeException("Предложение #{$suggestion->id} типа correction_hint без hint — повреждённая запись.");
        }

        if ($suggestion->analysis_id === null) {
            throw new RuntimeException("Предложение #{$suggestion->id} без analysis_id — correction_hint требует привязки к анализу.");
        }

        if ($suggestion->decided_by === null) {
            throw new RuntimeException("Предложение #{$suggestion->id} без decided_by — correction_hint требует автора решения.");
        }

        return DB::transaction(function () use ($suggestion): PromptSuggestion {
            $this->suggestions->createHint($suggestion);

            return $this->suggestions->markApplied($suggestion, null);
        });
    }

    private function findFileByKey(string $promptKey): string
    {
        return $this->canon->findPathByKey($promptKey)
            ?? throw new RuntimeException("Файл промта с key={$promptKey} не найден в объединённом пространстве корней канона.");
    }

    private function currentVersion(string $path): int
    {
        $front = $this->parseFront($path);

        return (int) $front['version'];
    }

    /**
     * Поднимает `version` во front-matter на 1 и заменяет тело файла, СОХРАНЯЯ остальные поля
     * front-matter (`document_type`/`key`/`step`/`priority`/`is_active`) — формат, который читает `PromptSeeder`
     * (не изобретать формат файла промта).
     */
    private function rewriteFile(string $path, string $newContent, int $newVersion): void
    {
        $front = $this->parseFront($path);
        $front['version'] = (string) $newVersion;

        $frontLines = [];
        foreach (['document_type', 'key', 'step', 'version', 'priority', 'is_active'] as $field) {
            if (! array_key_exists($field, $front)) {
                throw new RuntimeException("Файл промта без обязательного поля front-matter «{$field}»: {$path}");
            }

            $frontLines[] = "{$field}: {$front[$field]}";
        }

        $rewritten = "---\n".implode("\n", $frontLines)."\n---\n\n".trim($newContent)."\n";

        $written = file_put_contents($path, $rewritten, LOCK_EX);
        if ($written === false || $written !== strlen($rewritten)) {
            throw new RuntimeException("Не удалось записать обновлённый файл промта: {$path}");
        }
    }

    /**
     * @return array<string, string>
     */
    private function parseFront(string $path): array
    {
        $raw = file_get_contents($path);

        if ($raw === false || preg_match('/\A---\n(?<front>.*?)\n---\n/s', $raw, $matches) !== 1) {
            throw new RuntimeException("Файл промта без front-matter (---...---): {$path}");
        }

        $front = [];
        $lines = preg_split('/\n/', trim($matches['front']));

        if ($lines === false) {
            throw new RuntimeException("Файл промта с неразбираемым front-matter: {$path}");
        }

        foreach ($lines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $front[trim($name)] = trim($value);
        }

        return $front;
    }
}
