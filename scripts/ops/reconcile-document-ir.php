<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

require dirname(__DIR__, 2).'/vendor/autoload.php';
/** @var Application $app */
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$options = getopt('', ['after:', 'limit:', 'apply']);
$after = filter_var($options['after'] ?? 0, FILTER_VALIDATE_INT);
$limit = filter_var($options['limit'] ?? 100, FILTER_VALIDATE_INT);
if ($after === false || $after < 0 || ! $limit || $limit < 1 || $limit > 10000) {
    exit(2);
}
$status = $kernel->call('intel:ir:reconcile', ['--after' => $after, '--limit' => $limit, '--apply' => isset($options['apply'])]);
echo $kernel->output();
exit($status);
