<?php

declare(strict_types=1);

use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Intelligence\Ir\OfficeImageReader;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ToolContext;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = DB::connection('intel')->scalar('SELECT current_database()');
if (! is_string($db) || ! preg_match('/^intel_synthesis_[a-z0-9_]+$/D', $db) || config('intel.ir.storage') !== 'inline_zstd' || ! app()->environment('local', 'testing')) {
    throw new RuntimeException('Requires an isolated corpus database and inline storage.');
}
$reader = new OfficeImageReader;
$store = app(DocumentIrStore::class);
$inputs = json_decode(file_get_contents(resource_path('corpus/estimates/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
$failed = false;
foreach ($inputs['fixtures'] as $fixture) {
    $ext = $fixture['source_format'];
    if (! in_array($ext, ['docx', 'xlsx', 'ods', 'odt', 'xlsb'], true)) {
        continue;
    }
    $source = CorpusSource::open(resource_path('corpus/estimates/sources'), $fixture['source_path'], $fixture['size_bytes'], $fixture['sha256']);
    if (! $source) {
        throw new RuntimeException('Invalid source.');
    }
    $end = microtime(true) + 240;
    foreach ($reader->members($source->path, $ext) as $index => $member) {
        $row = ['code' => $fixture['code'], 'index' => $index, 'status' => $member['status']];
        if (isset($member['sha'],$member['data'],$member['ext'])) {
            $sha = $member['sha'];
            try {
                $ir = $store->get($sha);
                $row['resumed'] = $ir !== null;
                if ($ir === null) {
                    $ir = $reader->prepare($member['data'], $member['ext'], ToolContext::make(), $end);
                    $store->put($sha, $ir);
                }
                $restored = $store->get($sha);
                if ($restored?->toCanonicalJson() !== $ir->toCanonicalJson()) {
                    throw new RuntimeException('Office media conflict.');
                }
                $row['review'] = app(LocalDocumentReview::class)->review($restored);
                $row['blocks'] = count($restored->parts[0]['blocks'] ?? []);
            } catch (Throwable $error) {
                $row['failure'] = $error::class;
                $row['at'] = basename($error->getFile()).'#'.$error->getLine();
            }
        }
        $failed = $failed || ! isset($row['review']['digest']);
        echo json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL;
    }
    unset($source);
}
exit((int) $failed);
