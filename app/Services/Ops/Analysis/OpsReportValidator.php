<?php

declare(strict_types=1);

namespace App\Services\Ops\Analysis;

use App\Models\Ops\Incident;
use App\Services\Ops\Data\State;
use App\Support\SecretRedactor;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\CompliantValidator;
use RuntimeException;
use stdClass;

final class OpsReportValidator
{
    public function validate(string $json, AnalysisInput $input, Incident $current, CarbonImmutable $now): stdClass
    {
        if (strlen($json) > 8192) {
            throw new InvalidArgumentException('Oversized Ops report.');
        }

        try {
            $report = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Malformed Ops report.', previous: $exception);
        }
        if (! $report instanceof stdClass) {
            throw new InvalidArgumentException('Expected one JSON object.');
        }

        // The schema is flat. Every colon outside a JSON string must represent one distinct root key.
        $structure = preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"~s', '', $json);
        $fields = get_object_vars($report);
        if ($structure === null || substr_count($structure, ':') !== count($fields)) {
            throw new InvalidArgumentException('Repeated or nested Ops report keys.');
        }

        $schema = file_get_contents(__DIR__.'/report.v1.schema.json');
        if ($schema === false) {
            throw new RuntimeException('Missing Ops report schema.');
        }
        if (! (new CompliantValidator)->validate($report, $schema)->isValid()) {
            throw new InvalidArgumentException('Invalid ops.report.v1.');
        }

        if ($current->id !== $input->internalIncidentId || $current->state !== State::Open
            || $current->version !== $input->version || $current->rule_id !== $input->rule
            || $report->incident_id !== $input->incidentId || $report->analysis_id !== $input->analysisId
            || $report->incident_version !== $input->version || $now->lt($input->asOf) || $now->gte($input->expiresAt)) {
            throw new InvalidArgumentException('Stale or unrelated Ops report.');
        }

        $summary = $report->summary;
        if (! is_string($summary) || trim($summary) === '' || SecretRedactor::text($summary) !== $summary
            || preg_match('~[\p{C}\p{Zl}\p{Zp}]|://|//|\b(?:mailto|data|javascript):|[\pL\d-]+\.[\pL]{2,}\b|\b(?:sk-|gh[pousr]_|github_pat_|AKIA)[\w-]{8,}~iu', $summary) !== 0) {
            throw new InvalidArgumentException('Unsafe Ops summary.');
        }

        $facts = array_column($input->facts, null, 'ref');
        $incomplete = false;
        $observed = false;
        if (! is_array($report->evidence)) {
            throw new InvalidArgumentException('Missing evidence.');
        }
        foreach ($report->evidence as $ref) {
            if (! is_string($ref) || ! isset($facts[$ref])) {
                throw new InvalidArgumentException('Unknown evidence.');
            }
            $fact = $facts[$ref];
            $observed = $observed || $fact['complete'];
            $incomplete = $incomplete || ! $fact['complete'] || ($fact['truncated'] ?? false) === true;
        }
        if ($report->verdict === 'insufficient_data' ? ! $incomplete : ! $observed) {
            throw new InvalidArgumentException('Evidence does not support the verdict.');
        }

        return $report;
    }
}
