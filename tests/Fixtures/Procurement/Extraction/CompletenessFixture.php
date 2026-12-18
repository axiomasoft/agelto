<?php

declare(strict_types=1);

namespace Tests\Fixtures\Procurement\Extraction;

use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use RuntimeException;
use Symfony\Component\Process\Process;

final class CompletenessFixture
{
    /** @return array<string,mixed> */
    public static function prepare(int $case): array
    {
        $command = $case === 599 ? ['pdf-manifest', resource_path('corpus/estimates/samples/EST-PDF-VOR-599.pdf')] : ['excel-prepare', resource_path("corpus/estimates/samples/EST-XLSX-RIM-{$case}.xlsx"), '--include-raw-cells', 'false'];
        $binary = (new DocKitRunner)->binary() ?? throw new RuntimeException('Соберите tools/estimates-kit через cargo build --release --offline.');
        $process = new Process([$binary, ...$command]);
        $result = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $case === 599 ? ['position_manifest' => $result] : $result;
    }
}
