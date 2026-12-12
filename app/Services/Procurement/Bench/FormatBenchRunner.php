<?php

declare(strict_types=1);

namespace App\Services\Procurement\Bench;

use App\Dto\Procurement\Bench\BenchCellResult;
use App\Repositories\Procurement\Analyzers\Estimate\EvaluationRepository;
use ControLlm\Errors\UnsupportedConsumer;

/** Read-only planning matrix. Live benchmarking requires its own durable paid-operation owner. */
final readonly class FormatBenchRunner
{
    public function __construct(private EvaluationRepository $evaluations = new EvaluationRepository) {}

    public const array VARIANTS = ['default', 'text', 'text_grid', 'structured_xml', 'pdf_alt'];

    /**
     * @param  list<string>  $onlyCodes
     * @param  list<string>  $onlyVariants
     * @return array{mode:string,generated_at:string,route:array{provider:string,model:string},prompt_version_set:array<string,int>,cells:list<array<string,mixed>>,rejected:list<string>}
     */
    public function run(array $onlyCodes, array $onlyVariants, bool $dryRun, ?int $limit = null): array
    {
        if (! $dryRun) {
            throw new UnsupportedConsumer;
        }

        $variants = $onlyVariants === [] ? self::VARIANTS : $onlyVariants;
        $cells = [];
        $rejected = [];
        foreach ($this->evaluations->extractionExamples($onlyCodes, $limit) as $example) {
            if ($example->fixture === null || $example->documentVersion === null) {
                $rejected[] = (string) $example->id.': fixture/document_version missing';

                continue;
            }
            $fixture = $example->fixture;
            $version = $example->documentVersion;
            if (($fixture->type_profile['gold_source'] ?? null) !== 'deterministic') {
                continue;
            }
            if ($fixture->document_id !== $version->document_id) {
                $rejected[] = $fixture->code.': document is not the fixture working copy';

                continue;
            }
            foreach ($variants as $variant) {
                $representation = $this->evaluations->latestRepresentation($version->id, $variant);
                if ($representation === null) {
                    $cells[] = BenchCellResult::notApplicable($fixture->code, $variant)->toArray();

                    continue;
                }
                $tool = $representation->getAttribute('tool_version');
                if (! is_string($tool)) {
                    throw new \LogicException('Stored representation tool version is missing.');
                }
                $cells[] = BenchCellResult::dry($fixture->code, $variant, [
                    'kind' => $variant, 'tool' => $tool, 'size_bytes' => $representation->size_bytes,
                    'page_count' => $representation->page_count, 'token_estimate' => $representation->token_estimate],
                    ['route' => null, 'reason' => 'durable_owner_required'],
                    ['input_tokens' => $representation->token_estimate, 'input_cost_micros' => null], [])->toArray();
            }
        }

        return ['mode' => 'dry', 'generated_at' => now()->toIso8601String(), 'route' => ['provider' => 'unselected', 'model' => 'unselected'],
            'prompt_version_set' => [], 'cells' => $cells, 'rejected' => $rejected];
    }
}
