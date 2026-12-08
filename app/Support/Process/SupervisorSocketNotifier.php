<?php

declare(strict_types=1);

namespace App\Support\Process;

/**
 * Fail-open non-blocking Unix domain datagram (udg://) IPC emitter for the external Rust supervisor.
 * Strictly local Unix socket IPC; never performs TCP/UDP/HTTP/TLS network I/O.
 */
final class SupervisorSocketNotifier
{
    public static function sendDatagram(string $sockPath, string $payload): void
    {
        if ($sockPath === '' || str_contains($sockPath, "\0") || str_contains($sockPath, '://')) {
            return;
        }

        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client('udg://'.$sockPath, $errno, $errstr, 0);
        if ($stream === false) {
            return;
        }

        try {
            stream_set_blocking($stream, false);
            @fwrite($stream, $payload);
        } finally {
            @fclose($stream);
        }
    }
}
