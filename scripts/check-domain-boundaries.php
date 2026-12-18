<?php

declare(strict_types=1);

use Tests\Support\Architecture\QuerySites;

require_once __DIR__.'/../tests/Support/Architecture/QuerySites.php';

// Допуск ограничен конкретным методом и числом операций. Снятое исключение тоже требует пересмотра.
$exceptions = [
    'app/Services/Health/ApplicationReadiness.php' => [
        'Health', 'Проверка соединения через SELECT 1 под отдельным лимитом времени.',
        ['database:select' => 1],
    ],
    'app/Services/Health/PgTimeoutGuard.php' => [
        'Health', 'SAVEPOINT и восстановление таймаутов на том же соединении с PostgreSQL.',
        ['runWithPgTimeouts:statement' => 5, 'runWithPgTimeouts:selectOne' => 2,
            'runAuthorityRead:scalar' => 1, 'runAuthorityRead:statement' => 1, 'runAuthorityRead:selectOne' => 1],
    ],
    'app/Models/Procurement/Ai/Analysis.php' => [
        'Screening', 'Общая область поиска по русскому полнотекстовому индексу и тегам.',
        ['scopeWithScreeningSearch:whereRaw' => 1],
    ],
    'app/Models/Procurement/Estimate/Estimate.php' => [
        'Estimate', 'Общая область видимости опубликованной сметы и прежних анализов.',
        ['scopePrimary:whereRaw' => 1],
    ],
    'app/Services/PartitionCoverage.php' => [
        'Storage', 'Проверка системного каталога PostgreSQL, блокировка родителя и DDL партиций.',
        ['ensureMonths:scalar' => 1, 'ensure:statement' => 2, 'ensure:select' => 1, 'hasCoverageFor:select' => 1, 'createGap:statement' => 1],
    ],
    'app/Services/Storage/PartitionMaintenanceService.php' => [
        'Storage', 'Сессионный advisory lock, pg_partman, системный каталог и DDL партиций.',
        ['acquireAdvisoryLock:selectOne' => 1, 'releaseAdvisoryLock:selectOne' => 1, 'pgPartmanIsAvailable:selectOne' => 1,
            'maintainPartmanTable:statement' => 2, 'isRegisteredInPartman:selectOne' => 1,
            'dropExpiredFallback:statement' => 3, 'dropExpiredFallback:select' => 1, 'resolveParentTable:selectOne' => 1],
    ],
    'app/Services/Procurement/Process/Execution/SystemProcessClock.php' => [
        'Process.Execution', 'Адаптер серверного времени PostgreSQL.',
        ['dbNow:one' => 1],
    ],
    'app/Services/Procurement/Process/Infrastructure/ProcessTransaction.php' => [
        'Process.Infrastructure', 'Выбор изоляции и локальных таймаутов в начале транзакции.',
        ['execute:statement' => 3],
    ],
    'app/Services/Procurement/Process/Projection/MetricProjector.php' => [
        'Process.Projection', 'Короткий локальный таймаут блокировки проектора.',
        ['applyLocked:statement' => 1],
    ],
    'app/Services/Procurement/Process/Projection/ProjectionRebuilder.php' => [
        'Process.Projection', 'Изоляция снимка и локальные таймауты по оставшемуся времени перестройки.',
        ['boundByDeadline:statement' => 1, 'snapshot:statement' => 5],
    ],
    'app/Support/Database/PostgresAdvisoryLock.php' => [
        'Database', 'Транзакционная блокировка закупок по вычисленному в PostgreSQL ключу.',
        ['acquireProcurements:one' => 1, 'acquireProcurements:selectOne' => 1],
    ],
    'app/Support/Database/PostgresBulkInserter.php' => [
        'Database', 'Пакетная вставка с подсчётом затронутых строк либо выдачей ключей через RETURNING.',
        ['bulkInsertWithCount:select' => 1, 'bulkInsertWithCount:affectingStatement' => 1],
    ],
    'app/Support/Database/SqlRow.php' => [
        'Database', 'Примитивы чтения одной строки и списка типизированных строк.',
        ['one:selectOne' => 1, 'all:select' => 1],
    ],
];

$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false || ! is_dir($root.'/app')) {
    fwrite(STDERR, "Expected a repository root with app.\n");
    exit(2);
}
$problems = [];
$observed = [];
$accepted = 0;
$connectionSites = 0;
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = substr($file->getPathname(), strlen($root) + 1);
    if (! $file->isFile() || ! str_ends_with($path, '.php') || str_starts_with($path, 'app/Repositories/')) {
        continue;
    }
    $source = file_get_contents($file->getPathname());
    $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
    $methods = [];
    $direct = [];
    $method = '';
    $models = [];
    foreach (QuerySites::imports($tokens) as $import) {
        if (isDomainModel($import['fqn'])) {
            $models[$import['alias']] = true;
        }
    }
    foreach ($tokens as $i => $token) {
        if ($token->id === T_FUNCTION && ($tokens[$i + 1]->id ?? null) === T_STRING) {
            $method = $tokens[$i + 1]->text;
        }
        if ($token->id !== T_STRING || ($tokens[$i + 1]->text ?? '') !== '(' || $i < 2) {
            continue;
        }
        $methods[$token->line] = $method;
        if (in_array($tokens[$i - 1]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            $receiver = $tokens[$i - 2]->text;
            $isThisDb = $receiver === 'db'
                && ($tokens[$i - 4]->text ?? '') === '$this'
                && in_array($tokens[$i - 3]->id ?? null, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
            $isConnectionVar = in_array($receiver, ['$db', '$connection', 'connection'], true) || $isThisDb;
            if (($receiver !== '$this' && in_array($token->text, ['table', 'selectOne', 'statement', 'scalar', 'unprepared', 'affectingStatement', 'selectFromWriteConnection'], true))
                || ($isConnectionVar && in_array($token->text, ['select', 'insert', 'update', 'delete', 'cursor'], true))) {
                $direct[] = ['line' => $token->line, 'method' => $token->text, 'index' => $i];
                $connectionSites++;
            }
        }
        if ($tokens[$i - 1]->id !== T_DOUBLE_COLON || str_starts_with($path, 'app/Models/')) {
            continue;
        }
        $class = $tokens[$i - 2]->text;
        if (in_array($token->text, ['query', 'on', 'onWriteConnection', 'withoutGlobalScopes', 'withoutGlobalScope'], true)
            || ((isset($models[$class]) || isDomainModel($class))
                && preg_match('/^(?:where.*|find.*|first.*|all|select|with|create|insert|upsert|updateOrCreate|destroy|count|pluck|orderBy|latest|oldest|cursor|chunk|exists|doesntExist|value|sole|update|delete|truncate|paginate|simplePaginate|lazy|lazyById|each|chunkById|max|min|sum|avg)$/i', $token->text))) {
            $observed[$path][$method.':'.$class.'::'.$token->text][fragmentHash($tokens, $i)][] = $token->line;
        }
    }

    foreach ([...QuerySites::in($source), ...$direct] as $site) {
        $key = ($methods[$site['line']] ?? '').':'.$site['method'];
        if (($exceptions[$path][2][$key] ?? 0) < 1) {
            $observed[$path][$key][fragmentHash($tokens, $site['index'])][] = $site['line'];

            continue;
        }
        $exceptions[$path][2][$key]--;
        $accepted++;
    }
}
foreach ($exceptions as $path => [$owner, $reason, $sites]) {
    foreach (array_filter($sites) as $key => $unused) {
        $problems[] = "$path $key ($owner) unused exceptions: $unused";
    }
}
$baseline = json_decode(file_get_contents($root.'/scripts/sql-boundary-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($baseline as $path => $entry) {
    if (empty($entry['owner']) || ($entry['expires'] ?? '') < gmdate('Y-m-d') || empty($entry['sites'])) {
        $problems[] = "$path: missing owner, expired or empty SQL baseline";
    }
    foreach ($entry['sites'] as $key => $hashes) {
        foreach ($hashes as $hash => $count) {
            if ($count !== count($observed[$path][$key][$hash] ?? []) || $count < 1) {
                $problems[] = "$path $key $hash: SQL baseline count changed, remove resolved entries";
            }
            unset($observed[$path][$key][$hash]);
        }
    }
}
foreach ($observed as $path => $sites) {
    foreach ($sites as $key => $hashes) {
        foreach ($hashes as $hash => $lines) {
            $problems[] = "$path:".implode(',', $lines)." $key new SQL fragment $hash";
        }
    }
}
if ($problems !== []) {
    sort($problems);
    fwrite(STDERR, implode("\n", $problems)."\n");
    exit(1);
}
$audited = $accepted - $connectionSites;
echo "Domain boundaries OK. Reviewed sites outside repositories: $audited via QuerySites, $connectionSites via connection methods.\n";

function isDomainModel(string $class): bool
{
    $class = ltrim($class, '\\');

    return str_starts_with($class, 'App\\Models\\')
        || str_starts_with($class, 'ControLlm\\Infrastructure\\Eloquent\\')
        || str_starts_with($class, 'BrowseHub\\Infrastructure\\Eloquent\\')
        || str_starts_with($class, 'BrowseHub\\Models\\')
        || str_starts_with($class, 'Proxyma\\Infrastructure\\Eloquent\\')
        || str_starts_with($class, 'Proxyma\\Models\\');
}

/** Fingerprint the statement, including chained calls and multiline SQL, independently of line numbers. */
function fragmentHash(array $tokens, int $index): string
{
    $start = $index;
    while ($start > 0 && ! in_array($tokens[$start - 1]->text, [';', '{', '}'], true)) {
        $start--;
    }
    $fragment = [];
    for ($i = $start; isset($tokens[$i]) && $tokens[$i]->text !== ';'; $i++) {
        $fragment[] = $tokens[$i]->text;
    }

    return hash('sha256', json_encode($fragment, JSON_THROW_ON_ERROR));
}
