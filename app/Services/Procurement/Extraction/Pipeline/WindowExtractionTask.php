<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Enums\Procurement\Ai\TaskPurpose;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Spatie\LaravelData\Data;

final class WindowExtractionTask
{
    /** @var array<class-string, string> */
    private static array $schemaHashes = [];

    /** @return StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> */
    public static function for(AnalysisWindowSnapshot $window, RowRange|PageRange|PositionRange $range): StructuredTask
    {
        if ($range::class !== $window->range::class) {
            throw new \InvalidArgumentException('Range unit drift.');
        }
        $snapshot = $window->run->recipe->tasks->task(TaskPurpose::Rows);
        $isSoleRange = ($range == $window->range)
            && ($window->run->source === null
                || ($range instanceof PageRange && $range->start === 0 && $range->end === $window->run->source->pageCount));

        $responseType = self::resolveResponseType($window->run->source !== null, $snapshot->schema->hash);

        return new StructuredTask(
            $responseType,
            $snapshot->prompt,
            TaskPurpose::Rows,
            new ExtractionSemanticValidator(
                expected: $range,
                estimateOrdinal: $window->estimateOrdinal,
                sourceAnchors: $window->anchorsFor($range),
                positions: $window->run->source?->positions,
                blankPages: $window->run->source->blankPages ?? [],
                checkPositionTotals: false,
                arithmetic: $window->run->recipe->arithmetic,
                allowEmptySubslice: ! $isSoleRange,
                validateTotalParents: false,
            ),
            new CanonicalSchema((new JsonSchemaGenerator)->generate($responseType, canonical: true)),
        );
    }

    /** @return class-string<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> */
    private static function resolveResponseType(bool $anchored, string $pinnedSchemaHash): string
    {
        $candidates = $anchored
            ? [PageExtractionOutputV2::class, PageExtractionOutput::class]
            : [ExtractionOutputV2::class, ExtractionOutput::class];

        foreach ($candidates as $candidate) {
            if (self::schemaHash($candidate) === $pinnedSchemaHash) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    /** @param class-string<Data> $class */
    private static function schemaHash(string $class): string
    {
        return self::$schemaHashes[$class] ??= (new CanonicalSchema((new JsonSchemaGenerator)->generate($class, canonical: true)))->hash;
    }

    /** @return StructuredTask<ExtractionOutput|ExtractionOutputV2|PageExtractionOutput|PageExtractionOutputV2> */
    public static function forRepair(AnalysisWindowSnapshot $window, RowRange|PageRange|PositionRange $range): StructuredTask
    {
        if ($range::class !== $window->range::class) {
            throw new \InvalidArgumentException('Range unit drift.');
        }
        $snapshot = $window->run->recipe->tasks->task(TaskPurpose::Repair);
        $isSoleRange = ($range == $window->range)
            && ($window->run->source === null
                || ($range instanceof PageRange && $range->start === 0 && $range->end === $window->run->source->pageCount));

        $responseType = self::resolveResponseType($window->run->source !== null, $snapshot->schema->hash);

        return new StructuredTask(
            $responseType,
            $snapshot->prompt,
            TaskPurpose::Repair,
            new ExtractionSemanticValidator(
                expected: $range,
                estimateOrdinal: $window->estimateOrdinal,
                sourceAnchors: $window->anchorsFor($range),
                positions: $window->run->source?->positions,
                blankPages: $window->run->source->blankPages ?? [],
                checkPositionTotals: false,
                arithmetic: $window->run->recipe->arithmetic,
                allowEmptySubslice: ! $isSoleRange,
                validateTotalParents: false,
            ),
            new CanonicalSchema((new JsonSchemaGenerator)->generate($responseType, canonical: true)),
        );
    }
}
