<?php

declare(strict_types=1);

namespace App\Services\Procurement\Fixture;

use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;

/** Владеет временным файлом до завершения обработки одной записи. */
final readonly class CorpusSource
{
    private function __construct(public string $path, private bool $temporary) {}

    public static function open(string $directory, string $name, ?int $size, ?string $sha256): ?self
    {
        $base = realpath($directory);
        if ($base === false || $name === '' || in_array('..', explode('/', $name), true)) {
            return null;
        }

        $path = $base.'/'.$name;
        $plain = realpath($path);
        if ($plain !== false && is_file($plain) && str_starts_with($plain, $base.'/')) {
            return new self($plain, false);
        }

        if (! preg_match('/^[A-Za-z0-9_-]+\.[a-z0-9]+$/D', $name)) {
            return null;
        }
        $parts = is_file($path.'.gz') ? [$path.'.gz'] : glob($path.'.[0-9][0-9][0-9].gz');
        if (! $parts) {
            return null;
        }
        if ($size === null || $size < 1 || $sha256 === null) {
            throw new RuntimeException("Для распаковки {$name} нужны размер и SHA-256.");
        }

        $source = new self(PipelineTemporaryFile::create('corpus_', pathinfo($name, PATHINFO_EXTENSION)), true);
        $output = fopen($source->path, 'wb');
        if ($output === false) {
            throw new RuntimeException("Не удалось создать временный файл для {$name}.");
        }
        $remaining = $size;
        try {
            foreach ($parts as $part) {
                if (is_link($part) || ! is_file($part)) {
                    throw new RuntimeException("Некорректная часть архива {$name}.");
                }
                $input = gzopen($part, 'rb');
                if ($input === false) {
                    throw new RuntimeException("Не удалось открыть {$part}.");
                }
                try {
                    $written = stream_copy_to_stream($input, $output, $remaining + 1);
                    if ($written === false || $written > $remaining) {
                        throw new RuntimeException("Ошибка распаковки {$name}.");
                    }
                    $remaining -= $written;
                } finally {
                    gzclose($input);
                }
            }
        } finally {
            fclose($output);
        }
        if ($remaining !== 0 || hash_file('sha256', $source->path) !== $sha256) {
            throw new RuntimeException("Размер или SHA-256 распакованного {$name} не совпадает с манифестом.");
        }

        return $source;
    }

    public static function storedHash(Filesystem $storage, string $path): ?string
    {
        $stream = $storage->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    public function __destruct()
    {
        if ($this->temporary && is_file($this->path)) {
            unlink($this->path);
        }
    }
}
