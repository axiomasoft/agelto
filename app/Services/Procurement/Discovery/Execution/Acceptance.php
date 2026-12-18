<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use App\Services\Procurement\Discovery\Taxonomy\Novelty;
use App\Services\Procurement\Discovery\Text;
use App\Services\Procurement\Discovery\Validation\Outcome;
use App\Services\Procurement\Discovery\Validation\ValidatedResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Acceptance
{
    /**
     * Caller holds policy and run locks. Only masked data enters this transaction.
     *
     * @param  array<string,mixed>  $snapshot
     * @return list<string> new canonical type IDs
     */
    public function store(string $job, int $version, string $inputHash, array $snapshot, bool $complete, ValidatedResult $result): array
    {
        if ($result->outcome === Outcome::Insufficient) {
            return [];
        }
        if ($complete) {
            DB::update("UPDATE discovery.analyses SET superseded_at=clock_timestamp(),updated_at=clock_timestamp()
                WHERE document_version_id=? AND superseded_at IS NULL AND coverage->'complete'='true'::jsonb", [$version]);
        }
        $search = [];
        $clean = $result->clean;
        array_walk_recursive($clean, static function (mixed $value, string|int $key) use (&$search): void {
            if (is_string($value) && in_array($key, ['summary', 'label', 'quote'], true)) {
                $search[] = $value;
            }
        });
        $id = (string) Str::uuid();
        DB::table('discovery.analyses')->insert([
            'id' => $id, 'job_id' => $job, 'document_version_id' => $version, 'input_hash' => $inputHash,
            'source_snapshot' => Text::json($snapshot), 'schema_version' => 'document-discovery/1',
            'clean_result' => Text::json($result->clean), 'summary' => $result->summary, 'search_text' => implode("\n", array_unique($search)),
            'coverage' => Text::json(['complete' => $complete, 'fragments' => ['f1'], 'visual' => false]),
        ]);
        $new = $mentions = [];
        foreach ($result->mentions as $proposal) {
            $resolution = $proposal['resolution'];
            $term = $resolution->term;
            if ($resolution->novelty === Novelty::New) {
                DB::table('discovery.terms')->insert([
                    'id' => $term->id, 'kind' => $term->kind, 'code' => $term->code, 'label' => $term->label,
                    'definition' => $term->definition, 'first_analysis_id' => $id,
                ]);
                DB::table('discovery.names')->insert([
                    'term_id' => $term->id, 'kind' => $term->kind, 'normalized_name' => Text::normalize($term->label),
                    'original_name' => $term->label, 'is_primary' => true,
                ]);
                if ($complete && $term->kind === 'type') {
                    $new[] = $term->id;
                }
            } elseif ($resolution->novelty !== Novelty::ProbableAlias) {
                DB::update('UPDATE discovery.terms SET last_seen_at=clock_timestamp(),updated_at=clock_timestamp() WHERE id=?', [$term->id]);
            }
            $mentions[$term->id] ??= ['analysis_id' => $id, 'term_id' => $term->id, 'confidence' => $proposal['confidence'],
                'novelty' => $resolution->novelty->value, 'proposed_label' => $proposal['label'], 'rationale' => $proposal['reason'], 'evidence' => []];
            $mentions[$term->id]['evidence'][] = $proposal['evidence'] + ['novelty' => $resolution->novelty->value, 'label' => $proposal['label']];
        }
        foreach ($mentions as $mention) {
            $mention['evidence'] = Text::json($mention['evidence']);
            DB::table('discovery.mentions')->insert($mention);
        }

        return $new;
    }
}
