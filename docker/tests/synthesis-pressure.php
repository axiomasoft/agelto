<?php

declare(strict_types=1);

use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.' '.$failure->getMessage().PHP_EOL);
    exit(1);
});

if (getenv('SYNTHESIS_FIXTURE') !== 'isolated' || ! is_file('/.dockerenv')
    || config('database.connections.pgsql.host') !== 'trial-pg'
    || DB::scalar('SELECT current_database()') !== 'synthesis_receipt'
    || disk_total_space('/probe') !== 1048576.0
    || stat('/probe')['dev'] === stat('/')['dev']) {
    throw new RuntimeException('Expected disposable 1 MiB volume.');
}

config([
    'documents.backpressure.volumes' => array_fill_keys(['local', config('documents.disk'), config('acquisition.raw_html_disk')], '/probe'),
    'documents.backpressure.guard_disk' => true, 'documents.prepare.raster_batch_bytes' => 1,
    'documents.backpressure.download_bytes' => 524288, 'documents.backpressure.prepare_bytes' => 786432,
    'documents.backpressure.min_free_bytes' => 8192, 'documents.backpressure.min_free_inodes' => 4,
    'documents.backpressure.min_free_percent' => 1, 'documents.backpressure.resume_bytes' => 8192,
    'documents.backpressure.resume_inodes' => 4, 'documents.backpressure.reservation_inodes' => 1,
]);
DB::insert("INSERT INTO prc_storage_domains
    SELECT gen_random_uuid(),domain,1048576,1048576,0,1 FROM (VALUES ('documents.originals'),('documents.temporary')) d(domain)");
$pressure = app(DocumentBackpressure::class);
$check = static function (?string $reason) use ($pressure): void {
    $snapshot = $pressure->snapshot(report: true);
    if ($pressure->collectionStop() !== $reason || $snapshot->reason('prepare') !== $reason
        || $snapshot->reason('download') !== $reason || $pressure->diskReady() !== ($reason === null)
        || $pressure->paused('analysis') || $pressure->paused('publication')) {
        throw new RuntimeException('Unexpected pressure state for '.($reason ?? 'ready'));
    }
    echo json_encode(['stop' => $reason, 'free_bytes' => disk_free_space('/probe')], JSON_THROW_ON_ERROR).PHP_EOL;
};
$check(null);
if (file_put_contents('/probe/bytes', str_repeat('x', 1048576)) !== 1048576 || disk_free_space('/probe') !== 0.0) {
    throw new RuntimeException('Could not exhaust bytes.');
}
$check('bytes');
unlink('/probe/bytes');
$check(null);
for ($i = 0; $i < 63; $i++) {
    touch('/probe/'.$i);
}
if (@touch('/probe/overflow')) {
    throw new RuntimeException('Inode limit was not enforced.');
}
$check('inodes');
for ($i = 0; $i < 63; $i++) {
    unlink('/probe/'.$i);
}
$check(null);
