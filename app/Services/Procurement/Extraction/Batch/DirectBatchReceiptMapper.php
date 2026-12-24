<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use InvalidArgumentException;
use stdClass;

/**
 * Преобразует строку ответа OpenAI Batch JSONL или элемент Gemini inlinedResponses
 * в `(httpStatus, body, headers)` для `ReceiptStore::put()` с fail-closed проверками.
 */
final readonly class DirectBatchReceiptMapper
{
    /** @var array<int, list<string>> */
    private const array GEMINI_ALLOWED_STATUSES_BY_CODE = [
        400 => ['INVALID_ARGUMENT', 'FAILED_PRECONDITION', 'OUT_OF_RANGE', 'BAD_REQUEST'],
        402 => ['FAILED_PRECONDITION', 'PAYMENT_REQUIRED', 'PERMISSION_DENIED', 'RESOURCE_EXHAUSTED'],
        429 => ['RESOURCE_EXHAUSTED', 'TOO_MANY_REQUESTS'],
        503 => ['UNAVAILABLE', 'SERVICE_UNAVAILABLE'],
    ];

    /**
     * @return array{status: int, body: string, headers: array<string, list<string>>}
     */
    public function map(
        string $provider,
        object $entry,
        string $jobId = '',
        string $manifestHash = '',
        ?string $errorFileId = null,
        string $customId = '',
    ): array {
        return match ($provider) {
            DirectBatchProvider::OpenAi->value => $this->mapOpenAiLine($entry, $jobId, $manifestHash, $errorFileId, $customId),
            DirectBatchProvider::Gemini->value => $this->mapGeminiEntry($entry),
            default => throw new InvalidArgumentException("Unsupported DirectBatch provider: {$provider}."),
        };
    }

    /**
     * @return array{status: int, body: string, headers: array<string, list<string>>}
     */
    public function mapOpenAiLine(
        object $line,
        string $jobId = '',
        string $manifestHash = '',
        ?string $errorFileId = null,
        string $customId = '',
    ): array {
        $response = property_exists($line, 'response') ? $line->response : null;
        $error = property_exists($line, 'error') ? $line->error : null;

        if ($response !== null && $error !== null) {
            throw new InvalidArgumentException('OpenAI batch line cannot contain both response and error.');
        }

        if ($response !== null) {
            if (! $response instanceof stdClass) {
                throw new InvalidArgumentException('OpenAI batch line response must be an object.');
            }

            $statusCode = $response->status_code ?? null;
            if (! is_int($statusCode) || $statusCode < 100 || $statusCode > 599) {
                throw new InvalidArgumentException('OpenAI batch response status_code must be a valid HTTP status integer.');
            }

            if (! property_exists($response, 'body') || (! is_object($response->body) && ! is_array($response->body))) {
                throw new InvalidArgumentException('OpenAI batch response body must be an object or array.');
            }

            $encodedBody = json_encode(
                $response->body,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            return [
                'status' => $statusCode,
                'body' => $encodedBody,
                'headers' => [],
            ];
        }

        if ($error !== null) {
            if (! $error instanceof stdClass) {
                throw new InvalidArgumentException('OpenAI batch line error must be an object.');
            }

            $errorCode = $error->code ?? null;
            $lineCustomId = property_exists($line, 'custom_id') ? $line->custom_id : null;
            $hasVerifiedBinding = $jobId !== ''
                && $manifestHash !== ''
                && $errorFileId !== null
                && $errorFileId !== ''
                && $customId !== ''
                && $lineCustomId === $customId;

            $encodedError = json_encode(
                ['error' => $error],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            if ($errorCode === 'batch_expired' && $hasVerifiedBinding) {
                return [
                    'status' => 410,
                    'body' => $encodedError,
                    'headers' => [],
                ];
            }

            return [
                'status' => 500,
                'body' => $encodedError,
                'headers' => [],
            ];
        }

        throw new InvalidArgumentException('OpenAI batch line must contain response or error.');
    }

    /**
     * @return array{status: int, body: string, headers: array<string, list<string>>}
     */
    public function mapGeminiEntry(object $entry): array
    {
        $response = property_exists($entry, 'response') ? $entry->response : null;
        $error = property_exists($entry, 'error') ? $entry->error : null;

        if ($response !== null && $error !== null) {
            throw new InvalidArgumentException('Gemini batch entry cannot contain both response and error.');
        }

        if ($response !== null) {
            if (! $response instanceof stdClass) {
                throw new InvalidArgumentException('Gemini batch entry response must be an object.');
            }

            $encodedBody = json_encode(
                $response,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            return [
                'status' => 200,
                'body' => $encodedBody,
                'headers' => [],
            ];
        }

        if ($error !== null) {
            if (! $error instanceof stdClass) {
                throw new InvalidArgumentException('Gemini batch entry error must be an object.');
            }

            $encodedError = json_encode(
                ['error' => $error],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );

            $status = $this->resolveProvenGeminiErrorHttpStatus($error);

            return [
                'status' => $status,
                'body' => $encodedError,
                'headers' => [],
            ];
        }

        throw new InvalidArgumentException('Gemini batch entry must contain response or error.');
    }

    private function resolveProvenGeminiErrorHttpStatus(stdClass $error): int
    {
        $code = $error->code ?? null;
        $message = $error->message ?? null;
        $status = $error->status ?? null;

        if (! is_int($code) || ! isset(self::GEMINI_ALLOWED_STATUSES_BY_CODE[$code])) {
            return 500;
        }

        if (! is_string($message) || trim($message) === '') {
            return 500;
        }

        if (! is_string($status) || trim($status) === '') {
            return 500;
        }

        $normalizedStatus = strtoupper(trim($status));
        if (! in_array($normalizedStatus, self::GEMINI_ALLOWED_STATUSES_BY_CODE[$code], true)) {
            return 500;
        }

        return $code;
    }
}
