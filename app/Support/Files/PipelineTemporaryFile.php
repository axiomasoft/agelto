<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Services\Procurement\Document\PrepareWorkspace;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

final class PipelineTemporaryFile
{
    private const string Directory = 'agelto-pipeline';

    public static function create(string $prefix, string $extension): string
    {
        self::assertSafePrefix($prefix);
        $directory = self::directory();

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create pipeline temporary directory: {$directory}");
        }

        $extension = ltrim($extension, '.');

        if ($extension === '' || preg_match('/^[a-z0-9]+$/i', $extension) !== 1) {
            throw new RuntimeException('Temporary file extension is invalid.');
        }

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $path = $directory.'/'.$prefix.bin2hex(random_bytes(16)).'.'.$extension;
            $handle = @fopen($path, 'x+b');

            if (! is_resource($handle)) {
                continue;
            }

            fclose($handle);
            chmod($path, 0600);

            return $path;
        }

        throw new RuntimeException('Cannot allocate a unique pipeline temporary file.');
    }

    public static function createDirectory(string $prefix): string
    {
        self::assertSafePrefix($prefix);
        $root = self::directory();

        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException("Cannot create pipeline temporary directory: {$root}");
        }

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $path = $root.'/'.$prefix.bin2hex(random_bytes(16));

            if (@mkdir($path, 0700)) {
                return $path;
            }
        }

        throw new RuntimeException('Cannot allocate a unique pipeline temporary workspace.');
    }

    public static function deleteDirectory(string $path): void
    {
        $normalizedRoot = self::normalizeAbsolutePath(self::directory());
        $normalizedPath = self::normalizeAbsolutePath($path);
        if ($normalizedRoot === null
            || $normalizedPath === null
            || ! str_starts_with($normalizedPath, $normalizedRoot.'/')
            || is_link($normalizedPath)) {
            throw new RuntimeException('Refusing to delete a directory outside the pipeline temporary root.');
        }

        (new Filesystem)->remove($normalizedPath);
    }

    public static function purgeOlderThan(int $seconds, int $limit = PHP_INT_MAX, bool $dryRun = false, ?int $now = null): int
    {
        if ($seconds < 1 || $limit < 1) {
            throw new \InvalidArgumentException('Temporary file retention must be positive.');
        }

        $directory = self::directory();

        if (! is_dir($directory)) {
            return 0;
        }

        $removed = 0;
        $cutoff = ($now ?? time()) - $seconds;

        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
            if ($removed >= $limit) {
                break;
            }
            if (! $file instanceof SplFileInfo || $file->getMTime() >= $cutoff) {
                continue;
            }

            if ($file->isLink()) {
                if ($dryRun || @unlink($file->getPathname())) {
                    $removed++;
                }

                continue;
            }

            if ($file->isDir()) {
                if (PrepareWorkspace::directoryHasActiveTools($file->getPathname())) {
                    continue;
                }
                if (! $dryRun) {
                    (new Filesystem)->remove($file->getPathname());
                }
                $removed++;

                continue;
            }

            if ($file->isFile() && ($dryRun || @unlink($file->getPathname()))) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function directory(): string
    {
        if (function_exists('app') && app()->bound('config')) {
            $configured = config('documents.temporary_directory');
            if (! app()->environment('testing')) {
                if (is_string($configured) && $configured !== '') {
                    return rtrim($configured, '/');
                }

                return storage_path('app/private/'.self::Directory);
            }

            $testingRoot = self::testingRoot();
            if (is_string($configured)) {
                $confined = self::confineToTestingRoot($configured, $testingRoot);
                if ($confined !== null) {
                    return $confined;
                }
            }

            return $testingRoot.'/'.self::Directory;
        }

        return rtrim(sys_get_temp_dir(), '/').'/'.self::Directory;
    }

    private static function testingRoot(): string
    {
        $testingTemp = config('testing.temp_root');
        if (is_string($testingTemp) && $testingTemp !== '') {
            return rtrim($testingTemp, '/');
        }

        return rtrim(sys_get_temp_dir(), '/');
    }

    private static function confineToTestingRoot(string $candidate, string $testingRoot): ?string
    {
        $normalizedRoot = self::normalizeAbsolutePath($testingRoot);
        $normalizedCandidate = self::normalizeAbsolutePath($candidate);
        if ($normalizedRoot === null || $normalizedCandidate === null) {
            return null;
        }

        if ($normalizedCandidate !== $normalizedRoot && ! str_starts_with($normalizedCandidate, $normalizedRoot.'/')) {
            return null;
        }

        $realRoot = realpath($normalizedRoot);
        if ($realRoot !== false) {
            $probe = $normalizedCandidate;
            while ($probe !== '/' && ! file_exists($probe)) {
                $parent = dirname($probe);
                if ($parent === $probe) {
                    break;
                }
                $probe = $parent;
            }
            $realProbe = realpath($probe);
            if ($realProbe === false || ($realProbe !== $realRoot && ! str_starts_with($realProbe, $realRoot.'/'))) {
                return null;
            }
        }

        return $normalizedCandidate;
    }

    private static function normalizeAbsolutePath(string $path): ?string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || ! str_starts_with($trimmed, '/')) {
            return null;
        }

        $parts = [];
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }

        return '/'.implode('/', $parts);
    }

    private static function assertSafePrefix(string $prefix): void
    {
        if ($prefix !== '' && (preg_match('/^[A-Za-z0-9_.-]+$/D', $prefix) !== 1 || str_contains($prefix, '..'))) {
            throw new RuntimeException('Temporary file prefix is invalid.');
        }
    }
}
