<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Repositories\Procurement\Intelligence\Ir\InspectionAccess;
use App\Repositories\Procurement\Intelligence\Ir\InspectionResults;
use App\Services\Procurement\Prepare\PartialPdfReview;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Сохраняет наблюдения ВОР, ТЗ и спецификации или проверяет неполный PDF без публикации и загрузки.')]
#[AsCommand(name: 'intel:document:inspect')]
#[Signature('intel:document:inspect {--actor-id=} {--procurement-id=} {--version-id=} {--scope=} {--work-id=} {--document-id=}')]
final class InspectDocumentCommand extends Command
{
    public function handle(InspectionResults $results): int
    {
        $scope = $this->option('scope');
        if (! is_string($scope) || ($scope !== 'partial_pdf' && ! isset(InspectionResults::TABLES[$scope]))) {
            return self::INVALID;
        }
        $ids = [];
        foreach (['actor-id', 'procurement-id', 'version-id'] as $name) {
            $id = filter_var($this->option($name), FILTER_VALIDATE_INT);
            if (! is_int($id) || $id < 1) {
                return self::INVALID;
            }
            $ids[] = $id;
        }
        try {
            if ($scope === 'partial_pdf') {
                $doc = filter_var($this->option('document-id'), FILTER_VALIDATE_INT);
                $work = $this->option('work-id');
                if (! is_int($doc) || $doc < 1 || ! is_string($work) || $work === '') {
                    return self::INVALID;
                }
                $sha = InspectionAccess::owner($ids[0], $ids[1], $ids[2]);
                $ir = app(PartialPdfReview::class)->read($ids[1], $doc, $ids[2], $work);
                if ($ir === null || InspectionAccess::owner($ids[0], $ids[1], $ids[2]) !== $sha) {
                    throw new \RuntimeException('Partial PDF unavailable.');
                }
                $pages = [];
                foreach ($ir->parts as $part) {
                    if (($part['kind'] ?? null) !== 'flow') {
                        continue;
                    }
                    if (($part['page'] ?? null) !== count($pages) + 1 || ! is_array($part['blocks'] ?? null)) {
                        throw new \RuntimeException('Inconsistent partial PDF.');
                    }
                    $pages[] = ['page' => count($pages) + 1, 'blocks' => count($part['blocks'])];
                }
                $this->line(json_encode(['complete' => false, 'pages' => $pages,
                    'gaps' => is_array($ir->meta['gaps'] ?? null) ? count($ir->meta['gaps']) : null], JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $result = $results->run($ids[0], $ids[1], $ids[2], $scope);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Проверка остановлена. Проверьте доступ, паузы, версию и результаты предыдущей проверки.');

            return self::FAILURE;
        }
    }
}
