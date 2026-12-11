<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Ai\PublicationRepository;
use App\Repositories\Procurement\Ai\ScreeningFinalizer;
use App\Services\Procurement\Extraction\Pipeline\ChunkCommitter;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Extraction\Publication\PublicationStageCodec;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Services\Procurement\Screening\ScreeningStageCodec;

/** Pure composition. Activation is wired with the coherent consumer/schema cutover. */
final class AnalysisRuntime
{
    public const string VERSION = 'analysis/2';

    public static function versionFor(StageCode $stage): string
    {
        return match ($stage) {
            StageCode::Screening, StageCode::Extraction => 'analysis/3',
            default => self::VERSION,
        };
    }

    public function register(StageRegistry $registry): void
    {
        $registry->register(StageCode::Screening, self::versionFor(StageCode::Screening));
        $registry->bindFinalization(StageCode::Screening, new ScreeningStageCodec, app(ScreeningFinalizer::class));
        $registry->bindHandler(StageCode::Screening, app(ScreeningHandler::class));
        $registry->register(StageCode::Extraction, self::versionFor(StageCode::Extraction));
        $registry->bindFinalization(StageCode::Extraction, new ExtractionStageCodec, app(ChunkCommitter::class));
        $registry->bindHandler(StageCode::Extraction, app(ExtractionHandler::class));
        $registry->register(StageCode::Publication, self::VERSION);
        $registry->bindFinalization(StageCode::Publication, new PublicationStageCodec, app(PublicationRepository::class));
        $registry->bindHandler(StageCode::Publication, app(PublicationHandler::class));
    }
}
