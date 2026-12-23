<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Intelligence\Package\SubjectKind;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentLocator;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Regions\RegionInput;
use Illuminate\Support\Facades\DB;

/**
 * Проекция уже проверенных и обезличенных фактов. Не переносит цитаты в основную БД.
 * Запись всей партии происходит под блокировками финализатора вместе с publication_status.
 *
 * @phpstan-type Fact array{analysis_run_id:string, ordinal:int, fact_kind:string, source_address:string, fact:string}
 */
final readonly class RegionFacts
{
    /** @param non-empty-list<Fact> $rows */
    private function __construct(private AiDocumentType $type, private array $rows, private ?int $procurement) {}

    public static function prepare(
        AiDocumentType $type,
        string $run,
        int $version,
        int $representation,
        DocumentExtractionEnvelope $envelope,
        int $document,
        ?int $procurement,
    ): self {
        $text = app(RegionInput::class)->text($run);
        if ($text === null) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $subject = $procurement === null ? new SubjectRef(SubjectKind::WorkspaceProject, $document) : SubjectRef::procurement($procurement);
        $fragments = new FragmentLocator(FragmentManifest::fromRegion($subject, $version, $representation, $text, hash('sha256', $text)));
        $rows = [];
        $fields = match ($type) {
            AiDocumentType::TechSpec => ['tech_spec' => ['active_claims', 'value_kind']],
            AiDocumentType::ContractDraft => ['contract_draft' => ['terms', 'category'], 'schedule' => ['entries', 'date_role']],
            default => throw new PublicationBlocked(BlockedReason::ChunkConflict),
        };
        foreach ($envelope->sections as $section) {
            $role = $section['role'] ?? null;
            if (! is_string($role) || ! isset($fields[$role])) {
                continue;
            }
            [$key, $kind] = $fields[$role];
            $payload = $section['payload'] ?? null;
            if (! is_array($payload) || ! is_array($payload[$key] ?? null) || ! array_is_list($payload[$key])
                || count($payload[$key]) !== ($section['claims_count'] ?? null)) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            foreach ($payload[$key] as $fact) {
                if (! is_array($fact) || ! is_string($fact[$kind] ?? null)
                    || ! is_array($fact['evidence'] ?? null) || $fact['evidence'] === []) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $factKind = $fact[$kind];
                $addresses = [];
                foreach ($fact['evidence'] as $evidence) {
                    if (! is_array($evidence) || ! is_array($evidence['locator'] ?? null)
                        || ! is_string($evidence['fragment_id'] ?? null) || ! is_string($evidence['quote'] ?? null)) {
                        throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                    }
                    $part = $fragments->locate($evidence['fragment_id'], quote: $evidence['quote'])->part;
                    $locator = $part?->locator($type === AiDocumentType::TechSpec ? $evidence['quote'] : null);
                    if ($locator === null || $locator != $evidence['locator'] || ! is_string($locator['source_address'] ?? null)) {
                        throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                    }
                    $addresses[] = preg_replace('/^(sheet:\d+!)([A-Z]+\d+):\2$/D', '$1$2', $locator['source_address']) ?? $locator['source_address'];
                }
                if ($type === AiDocumentType::ContractDraft) {
                    $fact['document_status'] = $payload['document_status'] ?? null;
                    $fact['is_executed_fact'] = $payload['is_executed_fact'] ?? null;
                    if (($fact['category'] ?? null) === 'liability' && is_string($fact['payment_amount'] ?? null)
                        && is_string($fact['action'] ?? null) && preg_match('/(?:руб(?:ль|ля|лей)?|₽)\h*[.;]?$/iuD', $fact['action'])) {
                        $fact['currency'] = 'RUB';
                    }
                }
                unset($fact['evidence']);
                $fact['source_addresses'] = array_values(array_unique($addresses));
                $rows[] = [
                    'analysis_run_id' => $run, 'ordinal' => count($rows), 'fact_kind' => $factKind,
                    'source_address' => $addresses[0], 'fact' => json_encode($fact, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ];
            }
        }
        if ($rows === []) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }

        return new self($type, $rows, $procurement);
    }

    public function publish(string $run, AiDocumentType $type, ?int $procurement): void
    {
        CallerTransaction::require('Region facts');
        if ($run !== $this->rows[0]['analysis_run_id'] || $type !== $this->type || $procurement !== $this->procurement) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }
        $region = app(RegionPlanRepository::class)->forChild($run);
        if ($region === null || $region->string('analyzer') !== $type->value
            || DB::table('prc_document_version_runtime_states')
                ->where('document_version_id', $region->int('document_version_id'))
                ->where('namespace', DocumentIrProof::KEY)->whereNull('expires_at')
                ->where('payload->digest', $region->string('ir_hash'))
                ->where('payload->source', $region->string('source_hash'))
                ->where('payload->prepared', $region->string('prepared_hash'))
                ->whereRaw("payload @> '{\"exact\":true,\"structure_checked\":true}'::jsonb")
                ->sharedLock()->first() === null) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $table = $type === AiDocumentType::TechSpec ? 'prc_technical_requirements' : 'prc_contract_terms';
        DB::table($table)->insert($this->rows);
        if (DB::table($table)->where('analysis_run_id', $run)->count() !== count($this->rows)) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
    }
}
