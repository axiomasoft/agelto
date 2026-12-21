<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Screening\ScreeningPolicySnapshot;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;

final readonly class AnalysisRecipe
{
    public const int CODEC_VERSION = 2;

    public const string LEGACY_ATTACHED_ANALYZER = 'attached-estimate/1';

    public const string POSITION_ANALYZER = 'estimate-positions/3';

    public const string BOUNDED_DISCOVERY_ANALYZER = 'estimate-pages/2';

    public TaskManifest $tasks;

    public string $json;

    public ContentHash $hash;

    public function __construct(
        public ContentHash $preparationHash,
        public string $analyzerVersion,
        TaskManifest $tasks,
        public PinnedLlmContext $llm,
        public CoverageStrategy $coverage,
        public string $currency,
        public string $locale,
        public ScreeningPolicySnapshot $screening = new ScreeningPolicySnapshot,
        public ?ExtractionArithmeticPolicy $arithmetic = null,
    ) {
        if ($analyzerVersion === '' || preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $locale === '') {
            throw new \InvalidArgumentException('Incomplete semantic recipe.');
        }
        $this->tasks = self::normalizeTasks($tasks);
        $this->json = CanonicalJson::encode(['version' => self::CODEC_VERSION, 'preparation_hash' => $preparationHash->hex,
            'analyzer_version' => $analyzerVersion, 'tasks' => json_decode($this->tasks->json, flags: JSON_THROW_ON_ERROR), 'llm' => json_decode($llm->json, flags: JSON_THROW_ON_ERROR),
            'coverage' => $coverage->fields(), 'currency' => $currency, 'locale' => $locale, 'screening' => $screening->fields(),
            ...($arithmetic === null ? [] : ['arithmetic' => $arithmetic->fields()])]);
        $this->hash = ContentHash::of($this->json);
    }

    // Только эти версии могли сохранить DocumentExtractionInput для сметы.
    // Неизвестная версия не должна открывать полнофайловую отправку.
    public function supportsLegacyAttachment(): bool
    {
        return in_array($this->analyzerVersion, [self::LEGACY_ATTACHED_ANALYZER, 'estimate-pages/1', self::BOUNDED_DISCOVERY_ANALYZER], true);
    }

    public static function restore(string $json, int $version): self
    {
        $reader = PayloadReader::json($json);
        if ($version !== self::CODEC_VERSION || $reader->integer('version') !== self::CODEC_VERSION) {
            throw new \InvalidArgumentException('Unknown recipe codec; create a new analysis.');
        }
        $coverage = $reader->object('coverage');
        $degraded = $coverage->object->allowDegradedRepresentation ?? null;
        if (! is_bool($degraded)) {
            throw new \InvalidArgumentException('Invalid degraded representation policy.');
        }
        $screening = $reader->object('screening')->object;
        if ((! is_int($screening->confidence_low ?? null) && ! is_float($screening->confidence_low ?? null))
            || (! is_int($screening->confidence_high ?? null) && ! is_float($screening->confidence_high ?? null))
            || ! is_bool($screening->ignored_by_rule ?? null)) {
            throw new \InvalidArgumentException('Invalid screening policy snapshot.');
        }
        $arithmetic = property_exists($reader->object, 'arithmetic') ? $reader->object('arithmetic') : null;
        $recipe = new self(new ContentHash($reader->string('preparation_hash')), $reader->string('analyzer_version'),
            self::restoreTasks(CanonicalJson::encode($reader->object('tasks')->object)),
            PinnedLlmContext::restore(CanonicalJson::encode($reader->object('llm')->object)),
            new CoverageStrategy($coverage->integer('windowSpan'), $coverage->integer('overlap'), $coverage->integer('minSpan'),
                $coverage->integer('maxDepth'), $coverage->integer('maxSplits'), $degraded, property_exists($coverage->object, 'maxCallsPerWindow') ? $coverage->integer('maxCallsPerWindow') : CoverageStrategy::DEFAULT_MAX_CALLS), $reader->string('currency'), $reader->string('locale'),
            new ScreeningPolicySnapshot($screening->confidence_low, $screening->confidence_high, $screening->ignored_by_rule),
            $arithmetic === null ? null : new ExtractionArithmeticPolicy(
                roundingTolerance: $arithmetic->string('rounding_tolerance'),
                coefficientTolerance: $arithmetic->string('coefficient_tolerance'),
                verifierVersion: property_exists($arithmetic->object, 'verifier_version') ? $arithmetic->string('verifier_version') : null,
            ));
        if ($recipe->json !== CanonicalJson::encode($reader->object)) {
            throw new \InvalidArgumentException('Recipe snapshot drift or unrecognized fields.');
        }

        return $recipe;
    }

    /** Пакет сохраняет произвольные строковые коды. В Agelto снимок восстанавливает доменный enum. */
    public static function restoreTasks(string $json): TaskManifest
    {
        return self::normalizeTasks(TaskManifest::restore($json));
    }

    private static function normalizeTasks(TaskManifest $manifest): TaskManifest
    {
        return new TaskManifest(array_map(static function (TaskSnapshot $task): TaskSnapshot {
            try {
                $purpose = TaskPurpose::fromPurpose($task->purpose);
            } catch (\ValueError $error) {
                throw new \InvalidArgumentException('Unknown analysis task purpose.', previous: $error);
            }

            return new TaskSnapshot($purpose, $task->prompt, $task->schema, $task->contractVersion);
        }, $manifest->tasks));
    }

    public function assertSame(self $candidate): void
    {
        if ($this->hash != $candidate->hash) {
            throw new \InvalidArgumentException('Recipe drift requires a new analysis run.');
        }
    }
}
