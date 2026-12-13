<?php

declare(strict_types=1);

use App\Support\Streams\BoundedStreamException;
use App\Support\Streams\BoundedStreamHasher;

test('ограниченное копирование читает до одного лишнего байта и не пишет переполненную порцию', function (): void {
    $stream = fopen('php://memory', 'w+b');
    $copy = fopen('php://memory', 'w+b');
    try {
        fwrite($stream, 'abcdefghijk');
        rewind($stream);
        $positions = [];
        $tick = static function () use ($stream, &$positions): void {
            $positions[] = ftell($stream);
        };
        expect(fn () => BoundedStreamHasher::process($stream, 5, $copy, chunkSize: 4, capReadLength: true, onTick: $tick))
            ->toThrow(BoundedStreamException::class, 'exceeded byte ceiling');
        rewind($copy);
        expect($positions)->toBe([0, 4])
            ->and(ftell($stream))->toBe(6)
            ->and(stream_get_contents($copy))->toBe('abcd');
    } finally {
        fclose($stream);
        fclose($copy);
    }
});

test('при остановке на очередном tick чтение и запись прекращаются до следующей порции', function (): void {
    $stream = fopen('php://memory', 'w+b');
    $copy = fopen('php://memory', 'w+b');
    try {
        fwrite($stream, 'abcdefghijk');
        rewind($stream);
        $tick = static function () use ($stream): void {
            if (ftell($stream) > 0) {
                throw new LogicException('Работа остановлена');
            }
        };
        expect(fn () => BoundedStreamHasher::process($stream, 11, $copy, chunkSize: 4, onTick: $tick))
            ->toThrow(LogicException::class, 'Работа остановлена');
        expect(ftell($stream))->toBe(4)
            ->and(ftell($copy))->toBe(4);
    } finally {
        fclose($stream);
        fclose($copy);
    }
});

test('неполная запись останавливает копирование до следующего чтения', function (): void {
    $wrapper = new class
    {
        public mixed $context;

        private int $remaining = 2;

        public function stream_open(): bool
        {
            return true;
        }

        public function stream_write(string $bytes): int
        {
            $written = min(strlen($bytes), $this->remaining);
            $this->remaining -= $written;

            return $written;
        }
    };
    stream_wrapper_register('shortcopy', $wrapper::class);
    $stream = fopen('php://memory', 'w+b');
    $copy = fopen('shortcopy://sink', 'wb');
    try {
        fwrite($stream, 'abcdefgh');
        rewind($stream);
        expect(fn () => BoundedStreamHasher::process($stream, 8, $copy, chunkSize: 4, hash: false))
            ->toThrow(BoundedStreamException::class, 'write failed');
        expect(ftell($stream))->toBe(4);
    } finally {
        fclose($stream);
        fclose($copy);
        stream_wrapper_unregister('shortcopy');
    }
});
