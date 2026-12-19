<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Download;

use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use Illuminate\Support\Facades\Storage;

final readonly class DownloadStreams
{
    /**
     * @param  resource  $source
     * @param  resource  $destination
     */
    public function copyStream($source, $destination, ExecutionContext $execution): int
    {
        $total = 0;
        while (! feof($source)) {
            $execution->tick();
            $chunk = fread($source, 65536);
            if ($chunk === false) {
                throw new ArtifactUnavailable('Failed reading download chunk.');
            }
            if ($chunk === '') {
                continue;
            }
            if (fwrite($destination, $chunk) !== strlen($chunk)) {
                throw new ArtifactUnavailable('Failed writing staging chunk.');
            }
            $total += strlen($chunk);
        }

        return $total;
    }

    /** @param resource $stream */
    public function hashStream($stream): string
    {
        if (! @rewind($stream)) {
            throw new ArtifactUnavailable('Staging stream cannot be rewound.');
        }
        $ctx = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new ArtifactUnavailable('Failed hashing staging stream.');
            }
            if ($chunk !== '') {
                hash_update($ctx, $chunk);
            }
        }

        return hash_final($ctx);
    }

    /** @param int<1, max> $maxBytes */
    public function peekHead(BinaryBodyArtifact $binary, int $maxBytes = 16384): string
    {
        $stream = Storage::disk($binary->artifact->disk)->readStream($binary->artifact->key);
        if (! is_resource($stream)) {
            return '';
        }
        try {
            $head = fread($stream, $maxBytes);

            return is_string($head) ? $head : '';
        } finally {
            fclose($stream);
        }
    }

    public function removeBinary(BinaryBodyArtifact $body): bool
    {
        $disk = Storage::disk($body->artifact->disk);

        return $disk->delete($body->artifact->key) && ! $disk->exists($body->artifact->key);
    }
}
