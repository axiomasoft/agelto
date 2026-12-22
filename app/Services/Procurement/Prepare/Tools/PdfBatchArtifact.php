<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;

/**
 * Keep word offsets with their verified batch until assembly. No text or large arrays in checkpoints.
 * Legacy batch bodies are anchored UTF-8 followed by a newline and have no binary footer.
 */
final class PdfBatchArtifact
{
    public const string MIME = 'application/vnd.agelto.pdf-batch';

    private const string MAGIC = "PG01\0";

    private const int MAX_GEOMETRY_BYTES = 4194304;

    public static function encode(PdfBatchText $batch): string
    {
        if ($batch->pageGeometry === []) {
            return $batch->anchoredText;
        }
        $json = json_encode($batch->pageGeometry, JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_GEOMETRY_BYTES) {
            throw new \LengthException('PDF batch geometry exceeds the bounded envelope.');
        }

        $body = gzencode($json, 6);
        if ($body === false) {
            throw new ArtifactUnavailable('PDF geometry compression failed.');
        }

        return $batch->anchoredText.$body.pack('N', strlen($body)).self::MAGIC;
    }

    /**
     * Remove only the verified tail just appended to the final stream. Keep the body in place.
     *
     * @param  resource  $stream
     * @param  list<array<string,mixed>>  $geometry
     */
    public static function extract($stream, int $batchSize, array &$geometry, int &$remainingWords): int
    {
        $footer = 4 + strlen(self::MAGIC);
        $end = ftell($stream);
        if ($end === false || $end < $batchSize) {
            throw new ArtifactUnavailable('PDF batch not appended.');
        }
        if ($batchSize <= $footer) {
            return $end;
        }
        if (fseek($stream, -$footer, SEEK_CUR) !== 0 || ($bytes = fread($stream, $footer)) === false || strlen($bytes) !== $footer) {
            throw new ArtifactUnavailable('PDF batch footer unavailable.');
        }
        if (! str_ends_with($bytes, self::MAGIC)) {
            return $end;
        }
        $size = unpack('Nsize', $bytes);
        $length = $size === false ? null : $size['size'];
        if (! is_int($length) || $length <= 0 || $length > self::MAX_GEOMETRY_BYTES || $length + $footer >= $batchSize) {
            throw new ArtifactUnavailable('PDF batch geometry length invalid.');
        }
        $bodyEnd = $end - $length - $footer;
        if ($bodyEnd < 0 || fseek($stream, $bodyEnd) !== 0 || ($json = fread($stream, $length)) === false || strlen($json) !== $length
            || ! ftruncate($stream, $bodyEnd) || fseek($stream, $bodyEnd) !== 0) {
            throw new ArtifactUnavailable('PDF batch geometry unavailable.');
        }
        $decoded = gzdecode($json, self::MAX_GEOMETRY_BYTES);
        $pages = $decoded === false ? null : json_decode($decoded, true, 8);
        if (! is_array($pages) || ! array_is_list($pages)) {
            throw new ArtifactUnavailable('Invalid PDF batch geometry.');
        }
        foreach ($pages as $page) {
            if (! is_array($page) || ! is_array($page['words'] ?? null) || ! is_int($page['unmapped'] ?? null)) {
                throw new ArtifactUnavailable('Invalid PDF page geometry.');
            }
            $count = count($page['words']);
            if ($count > $remainingWords) {
                $page['words'] = array_slice($page['words'], 0, $remainingWords);
                $page['unmapped'] += $count - $remainingWords;
            }
            $remainingWords = max(0, $remainingWords - $count);
            /** @var array<string,mixed> $page */
            $geometry[] = $page;
        }

        return $bodyEnd;
    }
}
