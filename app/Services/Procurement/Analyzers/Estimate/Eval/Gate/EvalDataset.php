<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Models\Procurement\Ai\DatasetExample;
use App\Models\Procurement\Ai\EvalResult;
use App\Repositories\Procurement\Ai\DatasetExampleReadRepository;
use Illuminate\Support\Collection;
use UnexpectedValueException;

final readonly class EvalDataset
{
    public function __construct(
        private DatasetExampleReadRepository $datasetExamples,
    ) {}

    public function resolveDatasetVersion(?string $datasetVersion): string
    {
        $resolved = ($datasetVersion === null || $datasetVersion === '')
            ? config('ai.eval.dataset_version', 'v1')
            : $datasetVersion;

        if (! is_string($resolved) || $resolved === '') {
            throw new UnexpectedValueException('Значение --dataset-version и config(ai.eval.dataset_version) должно быть непустой строкой.');
        }

        return $resolved;
    }

    /**
     * @return array{exists: bool, holdout: list<string>, tune: list<string>, overlap: list<string>}
     */
    public function loadSplitMetadata(): array
    {
        $path = config('ai.fixtures.splits_path');
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return ['exists' => false, 'holdout' => [], 'tune' => [], 'overlap' => []];
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return ['exists' => false, 'holdout' => [], 'tune' => [], 'overlap' => []];
        }

        $decoded = json_decode($raw, associative: true);
        if (! is_array($decoded)) {
            return ['exists' => false, 'holdout' => [], 'tune' => [], 'overlap' => []];
        }

        $holdout = is_array($decoded['holdout'] ?? null)
            ? array_values(array_filter($decoded['holdout'], is_string(...)))
            : [];
        $tune = is_array($decoded['tune'] ?? null)
            ? array_values(array_filter($decoded['tune'], is_string(...)))
            : [];
        $overlap = array_values(array_intersect($holdout, $tune));

        return ['exists' => true, 'holdout' => $holdout, 'tune' => $tune, 'overlap' => $overlap];
    }

    /**
     * @param  Collection<int, DatasetExample>  $examples
     * @param  list<string>  $holdoutCodes
     * @return list<int>
     */
    public function detectExampleVersionLeakage(Collection $examples, array $holdoutCodes): array
    {
        if ($holdoutCodes === []) {
            return [];
        }

        $holdoutVersionIds = [];
        $tuneVersionIds = [];
        $evaluatedVersionIds = [];

        foreach ($examples as $example) {
            $versionId = (int) $example->document_version_id;
            $evaluatedVersionIds[] = $versionId;
            $code = $example->fixture?->code;
            if ($code === null) {
                continue;
            }

            if (in_array($code, $holdoutCodes, true)) {
                $holdoutVersionIds[$versionId] = true;
            } else {
                $tuneVersionIds[$versionId] = true;
            }
        }

        $directLeakage = array_map('intval', array_keys(array_intersect_key($holdoutVersionIds, $tuneVersionIds)));
        $crossSplitDb = $this->datasetExamples->crossSplitDocumentVersionIds($evaluatedVersionIds, $holdoutCodes);

        $all = array_values(array_unique([...$directLeakage, ...$crossSplitDb]));
        sort($all);

        return $all;
    }

    /**
     * @param  Collection<int, EvalResult>  $results
     * @param  list<string>  $holdoutCodes
     * @return list<int>
     */
    public function detectVersionLeakage(Collection $results, array $holdoutCodes): array
    {
        if ($holdoutCodes === []) {
            return [];
        }

        $holdoutVersionIds = [];
        $tuneVersionIds = [];
        $evaluatedVersionIds = [];

        foreach ($results as $result) {
            $example = $result->datasetExample;
            if ($example === null) {
                continue;
            }
            $versionId = (int) $example->document_version_id;
            $evaluatedVersionIds[] = $versionId;
            $code = $example->fixture?->code;
            if ($code === null) {
                continue;
            }

            if (in_array($code, $holdoutCodes, true)) {
                $holdoutVersionIds[$versionId] = true;
            } else {
                $tuneVersionIds[$versionId] = true;
            }
        }

        $directLeakage = array_map('intval', array_keys(array_intersect_key($holdoutVersionIds, $tuneVersionIds)));
        $crossSplitDb = $this->datasetExamples->crossSplitDocumentVersionIds($evaluatedVersionIds, $holdoutCodes);

        $all = array_values(array_unique([...$directLeakage, ...$crossSplitDb]));
        sort($all);

        return $all;
    }
}
