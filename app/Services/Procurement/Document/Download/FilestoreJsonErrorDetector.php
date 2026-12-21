<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

/**
 * Detects short EIS filestore JSON error envelopes (121-141 B UTF-8) before blob or DocumentVersion creation.
 *
 * Verified live dev MinIO template (141 B, application/json):
 * `{"message":"Ошибка доступа. Файл с uri priz/<UID> не опубликован","status":"ERROR"}`
 */
final class FilestoreJsonErrorDetector
{
    public const int MAX_ERROR_BYTES = 1024;

    private const array ALLOWED_MIMES = [
        '',
        'application/json',
        'text/json',
        'text/plain',
        'application/octet-stream',
    ];

    private const array ALLOWED_KEYS = [
        'message',
        'status',
        'code',
        'error',
    ];

    private const string MESSAGE_MARKER_PATTERN = '/не\s+опубликован|ошибка\s+доступа|файл\s+с\s+uri|файл\s+не\s+найден|временно\s+недоступен|ошибка\s+при\s+обработке/iu';

    /**
     * @return array{reasonCode: string, message: string}|null
     */
    public static function detect(string $prefix, string $mime, ?int $totalBytes = null): ?array
    {
        if ($prefix === '' || strlen($prefix) > self::MAX_ERROR_BYTES) {
            return null;
        }

        if ($totalBytes !== null && $totalBytes > self::MAX_ERROR_BYTES) {
            return null;
        }

        $baseMime = strtolower(trim(explode(';', $mime)[0]));
        if (! in_array($baseMime, self::ALLOWED_MIMES, true)) {
            return null;
        }

        $normalized = str_starts_with($prefix, "\xEF\xBB\xBF") ? substr($prefix, 3) : $prefix;
        $trimmed = trim($normalized);
        if ($trimmed === '' || ! str_starts_with($trimmed, '{') || ! str_ends_with($trimmed, '}')) {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (! is_array($decoded) || array_is_list($decoded)) {
            return null;
        }

        if (array_diff(array_keys($decoded), self::ALLOWED_KEYS) !== []) {
            return null;
        }

        $status = $decoded['status'] ?? null;
        $message = $decoded['message'] ?? null;
        if (! is_string($status) || strtoupper(trim($status)) !== 'ERROR' || ! is_string($message)) {
            return null;
        }

        $trimmedMessage = trim($message);
        if ($trimmedMessage === '' || preg_match(self::MESSAGE_MARKER_PATTERN, $trimmedMessage) !== 1) {
            return null;
        }

        $reasonCode = preg_match('/не\s+опубликован/iu', $trimmedMessage) === 1
            ? 'filestore_not_published'
            : 'filestore_json_error';

        return [
            'reasonCode' => $reasonCode,
            'message' => $trimmedMessage,
        ];
    }
}
