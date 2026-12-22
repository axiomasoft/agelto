<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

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
$check('IR compression', static fn () => extension_loaded('zstd'));
$check('detail retention', static fn () => config('acquisition.raw_html_retention_enabled') === true);
$check('detail storage listing', static function (): bool {
    $disk = Storage::disk(config('acquisition.raw_html_disk'));
    // Iterate a narrow prefix so a large archive is never enumerated.
    $disk->files('preflight/'.bin2hex(random_bytes(16)));

    return true;
});
foreach (['okpd2', 'okved2', 'ktru', 'kbk', 'okei', 'oktmo', 'etp', 'eis_doc_kinds',
    'eis_requirements', 'pp615_work_types', 'budget_levels', 'okopf'] as $classifier) {
    $table = 'ref_'.$classifier;
    $check($table, static fn () => DB::connection('pgsql')->table($table)->exists());
}
exit($failures === 0 ? 0 : 1);
