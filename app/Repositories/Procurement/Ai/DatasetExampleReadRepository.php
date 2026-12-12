<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Document\DocumentVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * Чтение `prc_ai_dataset_examples` — `estimate:eval:run`, `estimate:dataset:export`.
 */
final readonly class DatasetExampleReadRepository
{
    /**
     * Все document_version_id, связанные с holdout-эталонами через любую запись DatasetExample
     * (любая задача и ревизия) или напрямую через Fixture::document_id.
     *
     * @param  list<string>  $holdoutCodes
     * @return list<int>
     */
    public function holdoutDocumentVersionIds(array $holdoutCodes): array
    {
        if ($holdoutCodes === []) {
            return [];
        }

        $fromExamples = DatasetExample::query()
            ->whereHas('fixture', static function (Builder $fixtureQuery) use ($holdoutCodes): void {
                $fixtureQuery->whereIn('code', $holdoutCodes);
            })
            ->distinct()
            ->pluck('document_version_id')
            ->all();

        $holdoutDocumentIds = Fixture::query()
            ->whereIn('code', $holdoutCodes)
            ->whereNotNull('document_id')
            ->pluck('document_id')
            ->all();

        $fromFixtures = $holdoutDocumentIds === []
            ? []
            : DocumentVersion::query()
                ->whereIn('document_id', $holdoutDocumentIds)
                ->pluck('id')
                ->all();

        $merged = array_values(array_unique(array_map(
            static fn (mixed $id): int => is_int($id) || is_numeric($id) ? (int) $id : 0,
            [...$fromExamples, ...$fromFixtures],
        )));

        return $this->versionsWithSameContent($merged);
    }

    /**
     * Одинаковые байты разных документов и доменов хранения принадлежат одной выборке.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function versionsWithSameContent(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $hashes = DocumentVersion::query()->select('content_hash')->whereIntegerInRaw('id', $ids);

        $versions = DocumentVersion::query()
            ->whereIn('content_hash', $hashes)
            ->orderBy('id')
            ->pluck('id');

        return array_values(array_map(
            static fn (mixed $id): int => is_int($id) || (is_string($id) && ctype_digit($id))
                ? (int) $id
                : throw new \UnexpectedValueException('Invalid document version ID.'),
            $versions->all(),
        ));
    }

    /**
     * Все document_version_id из переданного списка, имеющие ассоциации одновременно с holdout и non-holdout
     * (по всем ревизиям и задачам DatasetExample, а также через Fixture::document_id).
     *
     * @param  list<int>  $documentVersionIds
     * @param  list<string>  $holdoutCodes
     * @return list<int>
     */
    public function crossSplitDocumentVersionIds(array $documentVersionIds, array $holdoutCodes): array
    {
        if ($documentVersionIds === [] || $holdoutCodes === []) {
            return [];
        }

        $versionIds = array_values(array_unique(array_map('intval', $documentVersionIds)));
        $holdoutSet = array_intersect($this->versionsWithSameContent($versionIds), $this->holdoutDocumentVersionIds($holdoutCodes));
        if ($holdoutSet === []) {
            return [];
        }

        $nonHoldoutFromExamples = DatasetExample::query()
            ->whereIntegerInRaw('document_version_id', $holdoutSet)
            ->where(static function (Builder $query) use ($holdoutCodes): void {
                $query->whereNull('fixture_id')
                    ->orWhereHas('fixture', static function (Builder $fixtureQuery) use ($holdoutCodes): void {
                        $fixtureQuery->whereNotIn('code', $holdoutCodes);
                    });
            })
            ->distinct()
            ->pluck('document_version_id')
            ->all();

        $nonHoldoutDocIds = Fixture::query()
            ->whereNotIn('code', $holdoutCodes)
            ->whereNotNull('document_id')
            ->pluck('document_id')
            ->all();

        $nonHoldoutFromFixtures = $nonHoldoutDocIds === []
            ? []
            : DocumentVersion::query()
                ->whereIntegerInRaw('id', $holdoutSet)
                ->whereIn('document_id', $nonHoldoutDocIds)
                ->pluck('id')
                ->all();

        $crossSplit = array_values(array_unique(array_map(
            static fn (mixed $id): int => is_int($id) || is_numeric($id) ? (int) $id : 0,
            [...$nonHoldoutFromExamples, ...$nonHoldoutFromFixtures],
        )));

        return array_values(array_intersect($this->versionsWithSameContent($crossSplit), $versionIds));
    }

    /**
     * @param  list<string>  $holdoutCodes
     * @return Collection<int, DatasetExample>
     */
    public function forTask(string $task, string $split, array $holdoutCodes, ?int $limit): Collection
    {
        $holdoutVersionIds = $this->holdoutDocumentVersionIds($holdoutCodes);

        $query = DatasetExample::query()
            ->selectRaw('DISTINCT ON (document_version_id) *')
            ->where('task', $task)
            ->with(['documentVersion', 'fixture']);

        if ($split === 'holdout') {
            $query->where(static function (Builder $holdoutQuery) use ($holdoutCodes, $holdoutVersionIds): void {
                $holdoutQuery->whereHas('fixture', static function (Builder $fixtureQuery) use ($holdoutCodes): void {
                    $fixtureQuery->whereIn('code', $holdoutCodes);
                });
                if ($holdoutVersionIds !== []) {
                    $holdoutQuery->orWhereIntegerInRaw('document_version_id', $holdoutVersionIds);
                }
            });
        } elseif ($split === 'tune') {
            $query->whereHas('fixture', static function (Builder $fixtureQuery) use ($holdoutCodes): void {
                $fixtureQuery->whereNotIn('code', $holdoutCodes);
            });
            if ($holdoutVersionIds !== []) {
                $query->getQuery()->whereIntegerInRaw('document_version_id', $holdoutVersionIds, not: true);
            }
        }

        $query->orderBy('document_version_id')->orderByDesc('version')->orderByDesc('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * SFT-кандидаты: «экспортируемые» (основание доверия — `source=deterministic` ИЛИ
     * непустой `verified_at`) записи, ПОСЛЕДНЯЯ по `version` на пару (`document_version_id`,
     * `task`) — `DISTINCT ON` (Postgres) при сортировке `document_version_id ASC, version DESC`
     * даёт ровно эту запись без буферизации в PHP. `--source` СУЖАЕТ отбор, основание доверия не
     * отменяет.
     *
     * @param  list<string>  $sources
     * @param  list<string>  $holdoutCodes
     * @return LazyCollection<int, DatasetExample>
     */
    public function exportableSft(string $task, array $sources, string $split = 'all', array $holdoutCodes = []): LazyCollection
    {
        $query = DatasetExample::query()
            ->selectRaw('DISTINCT ON (document_version_id) *')
            ->where('task', $task)
            ->where(function (Builder $trust): void {
                $trust->where('source', 'deterministic')->orWhereNotNull('verified_at');
            })
            ->with(['documentVersion', 'fixture']);

        if ($sources !== []) {
            $query->whereIn('source', $sources);
        }

        $this->applySplitFilter($query, $split, $holdoutCodes);

        // `lazy()`, не `cursor()`: `cursor()` игнорирует `with()`, и каждая связь догружалась бы по запросу на строку.
        return $query->orderBy('document_version_id')->orderByDesc('version')->orderByDesc('id')->lazy();
    }

    /**
     * Записи, отсеянные основанием доверия из пула SFT-кандидатов (для счётчика `not_trusted`) — считается ОТДЕЛЬНЫМ агрегатом, а не молча вычитается из `exportableSft`
     * (каждый пропуск должен попадать в отчёт).
     *
     * @param  list<string>  $sources
     */
    public function countNotTrusted(string $task, array $sources): int
    {
        $query = DatasetExample::query()
            ->where('task', $task)
            ->where('source', '!=', 'deterministic')
            ->whereNull('verified_at');

        if ($sources !== []) {
            $query->whereIn('source', $sources);
        }

        return $query->count();
    }

    /**
     * DPO-кандидаты: экспортируемая запись `source=corrected` с непустым
     * `analysis_id` — предшественник резолвится вызывающим через
     * `AnalysisReadRepository::parentOf` (по сохранённому `analysis_id` записи, а не через `activeForVersion`).
     *
     * @param  list<string>  $sources
     * @param  list<string>  $holdoutCodes
     * @return LazyCollection<int, DatasetExample>
     */
    public function exportableDpo(string $task, array $sources, string $split = 'all', array $holdoutCodes = []): LazyCollection
    {
        $query = DatasetExample::query()
            ->where('task', $task)
            ->where('source', 'corrected')
            ->whereNotNull('verified_at')
            ->whereNotNull('analysis_id')
            ->with(['documentVersion', 'fixture', 'analysis']);

        if ($sources !== []) {
            $query->whereIn('source', $sources);
        }

        $this->applySplitFilter($query, $split, $holdoutCodes);

        // `lazy()`, не `cursor()`: `cursor()` игнорирует `with()`; `id` в сортировке делает порядок страниц детерминированным.
        return $query->orderBy('document_version_id')->orderBy('version')->orderBy('id')->lazy();
    }

    /**
     * @param  Builder<DatasetExample>  $query
     * @param  list<string>  $holdoutCodes
     */
    private function applySplitFilter(Builder $query, string $split, array $holdoutCodes): void
    {
        if ($split === 'all' || $holdoutCodes === []) {
            return;
        }

        $holdoutVersionIds = $this->holdoutDocumentVersionIds($holdoutCodes);

        if ($split === 'holdout') {
            $query->where(static function (Builder $holdoutQuery) use ($holdoutCodes, $holdoutVersionIds): void {
                $holdoutQuery->whereHas('fixture', static function (Builder $fixtureQuery) use ($holdoutCodes): void {
                    $fixtureQuery->whereIn('code', $holdoutCodes);
                });
                if ($holdoutVersionIds !== []) {
                    $holdoutQuery->orWhereIntegerInRaw('document_version_id', $holdoutVersionIds);
                }
            });

            return;
        }

        if ($split === 'tune') {
            $query->whereDoesntHave('fixture', static function (Builder $fixtureQuery) use ($holdoutCodes): void {
                $fixtureQuery->whereIn('code', $holdoutCodes);
            });
            if ($holdoutVersionIds !== []) {
                $query->getQuery()->whereIntegerInRaw('document_version_id', $holdoutVersionIds, not: true);
            }
        }
    }

    /**
     * `source=corrected`-записи без сохранённого `analysis_id` (счётчик `no_analysis_id`) —
     * миграция не бэкафиллит существующие строки, только НОВЫЕ пишет `GoldExampleRecorder`.
     *
     * @param  list<string>  $sources
     */
    public function countMissingAnalysisId(string $task, array $sources): int
    {
        $query = DatasetExample::query()
            ->where('task', $task)
            ->where('source', 'corrected')
            ->whereNotNull('verified_at')
            ->whereNull('analysis_id');

        if ($sources !== []) {
            $query->whereIn('source', $sources);
        }

        return $query->count();
    }

    /**
     * `source=corrected`-записи без `verified_at` (счётчик `not_trusted` DPO-пула) — структурно
     * почти не встречается (`GoldExampleRecorder` пишет `verified_at` из `reviewed_at` при
     * КАЖДОМ approve), но пул трактуется по тому же основанию доверия, что SFT.
     *
     * @param  list<string>  $sources
     */
    public function countUntrustedCorrected(string $task, array $sources): int
    {
        $query = DatasetExample::query()
            ->where('task', $task)
            ->where('source', 'corrected')
            ->whereNull('verified_at');

        if ($sources !== []) {
            $query->whereIn('source', $sources);
        }

        return $query->count();
    }

    public function fixture(int $fixtureId): ?Fixture
    {
        return Fixture::query()->find($fixtureId);
    }

    /** @param list<int> $holdoutVersionIds */
    public function hasHoldoutVersion(Fixture $fixture, array $holdoutVersionIds): bool
    {
        return DocumentVersion::query()
            ->where('document_id', $fixture->document_id)
            ->whereIn('id', $holdoutVersionIds)
            ->exists();
    }

    public function analysisWithVersion(int $analysisId): ?Analysis
    {
        return Analysis::query()->with('documentVersion')->find($analysisId);
    }

    /** @param list<string> $holdoutCodes */
    public function hasHoldoutFixture(int $docId, array $holdoutCodes): bool
    {
        return Fixture::query()->where('document_id', $docId)->whereIn('code', $holdoutCodes)->exists();
    }

    /** @return array<int|string,string> */
    public function sources(): array
    {
        return DatasetExample::query()
            ->distinct()
            ->orderBy('source')
            ->pluck('source', 'source')
            ->map(static fn (mixed $label): string => is_string($label)
                ? $label
                : throw new \UnexpectedValueException('Ожидалось строковое название варианта.'))
            ->all();
    }

    public function latestForTask(Fixture $fixture, AnalysisStep $task): ?DatasetExample
    {
        return $fixture->datasetExamples()
            ->where('task', $task->value)
            ->orderByDesc('version')
            ->first();
    }
}
