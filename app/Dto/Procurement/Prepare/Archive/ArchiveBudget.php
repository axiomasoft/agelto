<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Prepare\Archive;

use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final readonly class ArchiveBudget
{
    private const int DEFAULT_MAX_DEPTH = 3;

    private const int DEFAULT_MAX_FILES = 200;

    private const int DEFAULT_MAX_ENTRY_MB = 100;

    private const int DEFAULT_MAX_TOTAL_MB = 500;

    private const int DEFAULT_MAX_RATIO = 100;

    private const int DEFAULT_MAX_PATH_LENGTH = 240;

    public function __construct(
        public int $maxDepth,
        public int $maxEntries,
        public int $maxEntryBytes,
        public int $maxTotalBytes,
        public int $maxCompressionRatio,
        public int $maxPathLength,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            maxDepth: self::nonNegativeInt('ai.prepare.archive.max_depth', self::DEFAULT_MAX_DEPTH),
            maxEntries: self::nonNegativeInt('ai.prepare.archive.max_files', self::DEFAULT_MAX_FILES),
            maxEntryBytes: self::positiveInt('ai.prepare.archive.max_entry_mb', self::DEFAULT_MAX_ENTRY_MB) * 1024 * 1024,
            maxTotalBytes: self::positiveInt('ai.prepare.archive.max_total_mb', self::DEFAULT_MAX_TOTAL_MB) * 1024 * 1024,
            maxCompressionRatio: self::positiveInt('ai.prepare.archive.max_ratio', self::DEFAULT_MAX_RATIO),
            maxPathLength: self::positiveInt('ai.prepare.archive.max_path_length', self::DEFAULT_MAX_PATH_LENGTH),
        );
    }

    public static function fromSettings(DocumentAcquisitionSettings $settings): self
    {
        return new self(
            maxDepth: $settings->archive_max_depth,
            maxEntries: $settings->archive_max_files,
            maxEntryBytes: $settings->archive_max_entry_mb * 1024 * 1024,
            maxTotalBytes: $settings->archive_max_total_mb * 1024 * 1024,
            maxCompressionRatio: $settings->archive_max_ratio,
            maxPathLength: $settings->archive_max_path_length,
        );
    }

    /**
     * Uses DocumentAcquisitionSettings by default, while honoring explicit config('ai.prepare.archive.*')
     * overrides when set in tests or environment.
     */
    public static function resolve(?DocumentAcquisitionSettings $settings = null): self
    {
        if ($settings === null) {
            try {
                $settings = app(DocumentAcquisitionSettings::class);
            } catch (MissingSettings|QueryException) {
                return self::fromConfig();
            }
        }

        $configuredDepth = self::nonNegativeInt('ai.prepare.archive.max_depth', self::DEFAULT_MAX_DEPTH);
        $configuredFiles = self::nonNegativeInt('ai.prepare.archive.max_files', self::DEFAULT_MAX_FILES);
        $configuredEntryMb = self::positiveInt('ai.prepare.archive.max_entry_mb', self::DEFAULT_MAX_ENTRY_MB);
        $configuredTotalMb = self::positiveInt('ai.prepare.archive.max_total_mb', self::DEFAULT_MAX_TOTAL_MB);
        $configuredRatio = self::positiveInt('ai.prepare.archive.max_ratio', self::DEFAULT_MAX_RATIO);
        $configuredPathLen = self::positiveInt('ai.prepare.archive.max_path_length', self::DEFAULT_MAX_PATH_LENGTH);

        return new self(
            maxDepth: $configuredDepth !== self::DEFAULT_MAX_DEPTH ? $configuredDepth : $settings->archive_max_depth,
            maxEntries: $configuredFiles !== self::DEFAULT_MAX_FILES ? $configuredFiles : $settings->archive_max_files,
            maxEntryBytes: ($configuredEntryMb !== self::DEFAULT_MAX_ENTRY_MB ? $configuredEntryMb : $settings->archive_max_entry_mb) * 1024 * 1024,
            maxTotalBytes: ($configuredTotalMb !== self::DEFAULT_MAX_TOTAL_MB ? $configuredTotalMb : $settings->archive_max_total_mb) * 1024 * 1024,
            maxCompressionRatio: $configuredRatio !== self::DEFAULT_MAX_RATIO ? $configuredRatio : $settings->archive_max_ratio,
            maxPathLength: $configuredPathLen !== self::DEFAULT_MAX_PATH_LENGTH ? $configuredPathLen : $settings->archive_max_path_length,
        );
    }

    private static function positiveInt(string $key, int $default): int
    {
        $value = config($key, $default);

        if (! is_int($value) || $value <= 0) {
            throw new \UnexpectedValueException("{$key} must be a positive integer.");
        }

        return $value;
    }

    private static function nonNegativeInt(string $key, int $default): int
    {
        $value = config($key, $default);

        if (! is_int($value) || $value < 0) {
            throw new \UnexpectedValueException("{$key} must be a non-negative integer.");
        }

        return $value;
    }
}
