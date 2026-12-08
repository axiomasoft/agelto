<?php

declare(strict_types=1);

namespace App\Services\Procurement\Detail;

use App\Dto\Procurement\Details\ProtocolData;
use Illuminate\Support\Facades\DB;

/**
 * Подбирает `current_version_id` документа-источника для протокола закупки.
 *
 * Связь устанавливается только при однозначном совпадении (ровно один кандидат):
 * 1) по номеру протокола (`source_number`) в заголовке или `external_id` документа;
 * 2) если в закупке ровно один активный документ с признаком протокола (`kind`/`title`).
 */
final readonly class ProtocolDocumentVersionResolver
{
    public function resolve(int $procurementId, ProtocolData $data): ?int
    {
        $candidates = DB::table('prc_documents')
            ->where('procurement_id', $procurementId)
            ->whereNull('removed_at')
            ->whereNotNull('current_version_id')
            ->get(['current_version_id', 'title', 'kind', 'external_id']);

        if ($candidates->isEmpty()) {
            return null;
        }

        $sourceNumber = is_string($data->sourceNumber) ? trim($data->sourceNumber) : '';
        if ($sourceNumber !== '') {
            $needle = mb_strtolower($sourceNumber);
            $byNumber = [];
            foreach ($candidates as $doc) {
                $versionId = $this->intOrNull($doc->current_version_id ?? null);
                if ($versionId === null) {
                    continue;
                }
                $haystack = mb_strtolower($this->stringOrEmpty($doc->title ?? null).' '.$this->stringOrEmpty($doc->external_id ?? null));
                if (str_contains($haystack, $needle)) {
                    $byNumber[] = $versionId;
                }
            }

            if (count($byNumber) === 1) {
                return $byNumber[0];
            }
        }

        $protocolDocs = [];
        foreach ($candidates as $doc) {
            $versionId = $this->intOrNull($doc->current_version_id ?? null);
            if ($versionId !== null && $this->isProtocolDocument($doc)) {
                $protocolDocs[] = $versionId;
            }
        }

        if (count($protocolDocs) === 1) {
            return $protocolDocs[0];
        }

        return null;
    }

    private function isProtocolDocument(object $document): bool
    {
        $title = mb_strtolower($this->stringOrEmpty($document->title ?? null));
        $kind = mb_strtolower($this->stringOrEmpty($document->kind ?? null));

        return str_contains($title, 'протокол') || str_contains($kind, 'протокол');
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_int($value) || is_numeric($value) ? (int) $value : null;
    }

    private function stringOrEmpty(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
