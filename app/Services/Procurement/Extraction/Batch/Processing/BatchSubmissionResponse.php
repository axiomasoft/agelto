<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch\Processing;

use JsonException;

final readonly class BatchSubmissionResponse
{
    /**
     * @return array{job_id: string, status: string}|null
     */
    public function parseSubmitSuccess(string $provider, string $body): ?array
    {
        if ($body === '') {
            return null;
        }

        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        if ($provider === 'openai') {
            $id = $decoded['id'] ?? null;
            if (! is_string($id) || preg_match('/^batch[A-Za-z0-9_-]{1,160}$/D', $id) !== 1) {
                return null;
            }
            $status = is_string($decoded['status'] ?? null) && $decoded['status'] !== ''
                ? $decoded['status']
                : 'validating';

            return ['job_id' => $id, 'status' => $status];
        }

        if ($provider === 'gemini') {
            $name = $decoded['name'] ?? null;
            if (! is_string($name) || preg_match('~^batches/[A-Za-z0-9_-]{1,160}$~D', $name) !== 1) {
                return null;
            }
            $status = $this->extractGeminiEntryState($decoded);

            return ['job_id' => $name, 'status' => $status];
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     */
    public function extractGeminiEntryState(array $entry): string
    {
        $metadata = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
        $state = $metadata['state'] ?? ($entry['state'] ?? null);

        return is_string($state) && $state !== '' ? $state : 'JOB_STATE_PENDING';
    }

    public function isDefiniteSubmitRejection(?int $status): bool
    {
        if ($status === null) {
            return false;
        }

        if ($status === 503) {
            return true;
        }

        return $status >= 400 && $status < 500 && ! in_array($status, [408, 409], true);
    }
}
