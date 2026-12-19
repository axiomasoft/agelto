<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use App\Dto\Procurement\Network\Http\HttpRequestPayload;

final class AgentHubRequestHash
{
    /** @param resource $stream */
    public static function sha256(mixed $stream): string
    {
        if (! rewind($stream)) {
            throw new \InvalidArgumentException('AgentHub request stream must be rewindable.');
        }
        $ctx = hash_init('sha256');
        $bytes = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 65_536);
            if ($chunk === false) {
                throw new \InvalidArgumentException('Unable to read AgentHub request stream.');
            }
            if ($chunk === '') {
                continue;
            }
            $bytes += strlen($chunk);
            if ($bytes > HttpRequestPayload::MAX_STREAM_WIRE_BYTES) {
                throw new \InvalidArgumentException('AgentHub request stream exceeds 51 MiB wire limit.');
            }
            hash_update($ctx, $chunk);
        }
        rewind($stream);

        return hash_final($ctx);
    }
}
