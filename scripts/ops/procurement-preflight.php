<?php

declare(strict_types=1);

use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$annual = in_array('--annual', $argv, true);
// This is a data readiness check, independent of daemon liveness.
$failures = 0;
$check = static function (string $name, callable $probe) use (&$failures): void {
    try {
        $ok = $probe() === true;
    } catch (Throwable $e) {
        $ok = false;
        $name .= ' ('.$e::class.')';
    }
    printf("%s %s\n", $ok ? 'OK' : 'FAIL', $name);
    $failures += (int) ! $ok;
};

foreach (['pgsql' => 'database/migrations', 'intel' => 'database/migrations/intel'] as $connection => $path) {
    $check($connection.' migrations', static function () use ($connection, $path): bool {
        $files = app('migrator')->getMigrationFiles(base_path($path));
        $applied = DB::connection($connection)->table('migrations')->pluck('migration')->all();

        return $files !== [] && array_diff(array_keys($files), $applied) === [];
    });
}
$check('separate intel database', static function (): bool {
    $main = DB::connection('pgsql');
    $intel = DB::connection('intel');

    return $main->getDatabaseName() !== $intel->getDatabaseName()
        && ! $main->getSchemaBuilder()->hasTable('intel_document_ir')
        && ! $intel->getSchemaBuilder()->hasTable('prc_procurements')
        && $intel->getSchemaBuilder()->hasTable('intel_document_ir')
        && $intel->getSchemaBuilder()->hasTable('intel_document_syntheses');
});
$check('IR enabled', static fn () => config('intel.ir.enabled') === true);
$check('IR writer', static fn () => app(DocumentIrRepository::class)->acceptsWrites());
$check('IR compression', static fn () => extension_loaded('zstd'));
$check('Redis', static fn () => (bool) app('redis')->connection()->ping());
$check('storage domains synchronized', static function (): bool {
    $limits = config()->array('documents.storage');
    $keys = array_unique(array_map(static fn (string $key): string => config()->string('documents.'.$key),
        ['download.durable_domain', 'download.temporary_domain', 'prepare.durable_domain', 'prepare.temporary_domain']));
    foreach ($keys as $key) {
        $domain = DB::table('prc_storage_domains')->where('domain_key', $key)->first();
        if ($domain === null || $domain->capacity_bytes !== ($limits[$key]['capacity_bytes'] ?? null)
            || $domain->high_watermark_bytes !== ($limits[$key]['high_watermark_bytes'] ?? null)) {
            return false;
        }
    }

    return true;
});
$check('no handler holds', static fn () => ! DB::table('prc_process_handler_holds')->where('state', 'held')->exists());
$check('raw detail policy', static fn () => config('acquisition.raw_html_retention_enabled') === ! $annual);
foreach (['7z', 'bsdtar', 'lsar', 'unar'] as $tool) {
    $check('archive tool '.$tool, static fn () => (new ExecutableFinder)->find($tool) !== null);
}
$check('bounded download and prepare queues', static function (): bool {
    $settings = config()->array('documents.backpressure');

    return $settings['max_downloaded'] > 0 && $settings['max_prepared'] > 0
        && $settings['initial_source_buffer'] === 0 && $settings['download_bytes'] > 0
        && $settings['prepare_bytes'] > $settings['download_bytes'];
});
$check('disk and inode guard', static function (): bool {
    $settings = config()->array('documents.backpressure');
    if (! $settings['guard_disk'] || $settings['min_free_bytes'] < 1 || $settings['min_free_inodes'] < 1
        || $settings['resume_bytes'] < 1 || $settings['resume_inodes'] < 1) {
        return false;
    }
    $snapshot = app(DocumentBackpressure::class)->snapshot(4);

    return $snapshot->downloadStop === null && $snapshot->diskStop === null;
});
if (! $annual) {
    $check('pilot GC disabled', static fn () => ! config()->boolean('documents.retention.enabled')
        && ! config()->boolean('documents.retention.representations_enabled'));
}
if ($annual) {
    $check('analysis consumers', static fn () => app(DocumentBackpressure::class)->consumersReady());
    $check('operator provisioned', static fn () => DB::table('users')->exists());
}
$check('detail storage listing', static function (): bool {
    $disk = Storage::disk(config('acquisition.raw_html_disk'));
    // Iterate a narrow prefix so a large archive is never enumerated.
    $disk->files('preflight/'.bin2hex(random_bytes(16)));

    return true;
});
$check('document object storage', static function (): bool {
    $disk = config()->string('documents.disk');
    if (config('filesystems.disks.'.$disk.'.driver') !== 's3') {
        return false;
    }
    Storage::disk($disk)->files('preflight/'.bin2hex(random_bytes(16)));

    return true;
});
foreach (['okpd2', 'okved2', 'ktru', 'kbk', 'okei', 'oktmo', 'etp', 'eis_doc_kinds',
    'eis_requirements', 'pp615_work_types', 'budget_levels', 'okopf'] as $classifier) {
    $table = 'ref_'.$classifier;
    $check($table, static fn () => DB::connection('pgsql')->table($table)->exists());
    if ($annual && in_array($classifier, ['okpd2', 'okved2'], true)) {
        $check($table.' known validity', static fn () => DB::connection('pgsql')->table($table)->exists()
            && ! DB::connection('pgsql')->table($table)->whereNull('valid_from')->exists());
    }
}
exit($failures === 0 ? 0 : 1);
