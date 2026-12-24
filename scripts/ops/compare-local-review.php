<?php

declare(strict_types=1);

use App\Services\Procurement\Fixture\CorpusSource;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = DB::connection('intel')->scalar('SELECT current_database()');
if (! is_string($db) || ! preg_match('/^intel_synthesis_[a-z0-9_]+$/D', $db)) {
    throw new RuntimeException('Expected an isolated intel_synthesis_* database.');
}
$store = app(DocumentIrStore::class);
$review = app(LocalDocumentReview::class);
$fixtures = json_decode(file_get_contents(resource_path('corpus/estimates/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
$checked = $same = $nonempty = $identical = 0;
foreach ($fixtures['fixtures'] as $fixture) {
    if ($fixture['gold_path'] === null) {
        continue;
    }
    $checked++;
    $result = ['code' => $fixture['code']];
    try {
        $ir = $store->get($fixture['sha256']) ?? throw new RuntimeException('Missing IR');
        $stored = $review->review($ir);
        $result['stored'] = $stored['positions'];
        $source = CorpusSource::open(resource_path('corpus/estimates/sources'), $fixture['source_path'], $fixture['size_bytes'], $fixture['sha256']);
        if (! $source) {
            throw new RuntimeException('Missing source');
        }
        $file = $review->file($source->path);
        $result['file'] = $file['positions'];
        $result['same'] = $file['digest'] !== null && $stored['digest'] === $file['digest'];
        $result['same_summary'] = $result['same'] && $stored === $file;
        $same += (int) $result['same'];
        $identical += (int) $result['same_summary'];
        $nonempty += (int) ($result['same'] && $file['positions'] > 0);
        $result['different_fields'] = array_keys(array_diff_assoc($file, $stored));
    } catch (Throwable $e) {
        $result['failure'] = $e::class;
        $result['at'] = basename($e->getFile()).'#'.$e->getLine();
    } finally {
        unset($source);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
}
echo json_encode(compact('checked', 'same', 'nonempty', 'identical'), JSON_THROW_ON_ERROR).PHP_EOL;
exit($checked > 0 && $checked === $identical ? 0 : 1);
