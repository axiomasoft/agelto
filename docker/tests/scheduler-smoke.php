<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\IsolatedPhpRunner;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Time\Monotonic;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Symfony\Component\Process\Process;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
(new LoadConfiguration)->bootstrap($app);

if (posix_geteuid() === 0 || posix_geteuid() !== posix_getpwnam('www-data')['uid']) {
    throw new RuntimeException('Unexpected scheduler user');
}
(new Process(['python3', '-c', 'import ctypes,fcntl,resource,subprocess']))->mustRun();
foreach (['7z', 'lsar', 'unar', 'bsdtar'] as $tool) {
    (new Process(['which', $tool]))->mustRun();
}
$dir = PipelineTemporaryFile::createDirectory('scheduler_');
$archive = $dir.'/fixture.zip';
$content = random_bytes(128);
$zip = new ZipArchive;
if ($zip->open($archive, ZipArchive::CREATE) !== true || ! $zip->addFromString('nested/file', $content) || ! $zip->close()) {
    throw new RuntimeException('ZIP creation failed');
}
$deadline = Monotonic::seconds() + 20;
$script = <<<'CODE'
$zip = new ZipArchive;
if ($zip->open($argv[2]) !== true) { exit(1); }
echo hash('sha256', $zip->getFromName('nested/file'));
CODE;
$digest = (new IsolatedPhpRunner)->run($script, [$archive], $dir, $deadline);
$bytes = (new BoundedToolProcess)->run(['7z', 'x', '-so', $archive, 'nested/file'], $dir, null, $deadline);
if ($digest !== hash('sha256', $content) || hash('sha256', $bytes) !== $digest || glob($dir.'/tool-*.active') !== []) {
    throw new RuntimeException('Nested recovery or supervisor cleanup failed');
}
echo "Scheduler archive recovery passed\n";
