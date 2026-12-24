<?php

declare(strict_types=1);

use App\Services\Procurement\Document\Admission\DiskBudget;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Config;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Run only against a new 4 MiB tmpfs, with no credentials, network or database.
if (disk_total_space('/guard') !== 4194304.0 || disk_free_space('/guard') !== 4194304.0
    || ! preg_match('~^tmpfs /guard tmpfs .*nr_inodes=64[, ]~m', (string) file_get_contents('/proc/mounts'))) {
    throw new RuntimeException('Expected a fresh 4 MiB /guard tmpfs with 64 inodes.');
}
mkdir('/guard/local');
mkdir('/guard/s3');
Config::swap(new Repository([
    'acquisition' => ['raw_html_disk' => 's3'],
    'documents' => [
        'disk' => 's3',
        'download' => ['disk' => 's3', 'temporary_disk' => 'local'],
        'prepare' => ['disk' => 's3', 'temporary_disk' => 'local'],
        'backpressure' => ['volumes' => ['local' => '/guard/local', 's3' => '/guard/s3']],
    ],
]));
$budget = new DiskBudget(524288, 8, 5, 1048576, 8, 2);
$check = static function (string $case, ?string $stop, ?string $prepare = null, string $charges = '{}') use ($budget): void {
    $actual = $budget->check($charges);
    $collection = $budget->collectionStop($charges, []);
    echo json_encode([$case, $actual, $collection], JSON_THROW_ON_ERROR).PHP_EOL;
    if ($actual !== ['download' => $stop, 'prepare' => $prepare] || $collection !== $stop) {
        throw new RuntimeException($case);
    }
};
$check('initial', null);
$check('two reservations on one device', 'bytes', charges: '{"s3":[1572864,1],"local":[1572864,1]}');
file_put_contents('/guard/local/data', str_repeat('a', 3145728));
$check('bytes soft', 'bytes');
file_put_contents('/guard/s3/extra', str_repeat('a', 786432));
$check('bytes hard', 'bytes', 'bytes');
unlink('/guard/local/data');
unlink('/guard/s3/extra');
$check('bytes reclaimed', null);
for ($i = 0; $i < 55; $i++) {
    touch('/guard/local/inode-'.$i);
    if ($i === 45) {
        $check('inodes soft', 'inodes');
    }
}
$check('inodes hard', 'inodes', 'inodes');
for ($i = 0; $i < 55; $i++) {
    unlink('/guard/local/inode-'.$i);
}
$check('recovered', null);
