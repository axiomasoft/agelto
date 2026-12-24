<?php

declare(strict_types=1);

use App\Repositories\Reference\EisAnalyticsDictionaryRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$schema = [
    'okei' => ['upsertOkei', ['national_code'], ['base_unit_code', 'si_factor']],
    'oktmo' => ['upsertOktmo', ['region_code', 'level'], ['parent_code']],
    'etp' => ['upsertEtp', [], ['url', 'aliases']],
    'eis_doc_kinds' => ['upsertEisDocKinds', ['canonical_role'], []],
    'eis_requirements' => ['upsertEisRequirements', ['law', 'kind'], ['normative_ref']],
    'pp615_work_types' => ['upsertPp615WorkTypes', [], []],
    'budget_levels' => ['upsertBudgetLevels', ['group_code'], []],
    'okopf' => ['upsertOkopf', ['group_code'], []],
];
$key = $argv[1] ?? '';
if (! isset($schema[$key]) || ! in_array($argc, [3, 4], true)
    || ($argc === 4 && $argv[3] !== '--apply='.DB::connection()->getDatabaseName())
    || ! is_file($argv[2])) {
    fwrite(STDERR, "Usage: php scripts/ops/import-eis-dictionary.php <dictionary> <file.jsonl> [--apply=<database>]\n");
    exit(2);
}
[$method, $extra, $optional] = $schema[$key];
$required = ['code', 'name', ...$extra];
$repo = new EisAnalyticsDictionaryRepository;
$seen = [];
$batch = [];
$hash = hash_init('sha256');
$file = new SplFileObject($argv[2], 'r');
DB::beginTransaction();
try {
    foreach ($file as $i => $line) {
        if ($line === false) {
            break;
        }
        hash_update($hash, $line);
        if (trim($line) === '') {
            continue;
        }
        $row = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        $error = 'Invalid '.$key.' row '.($i + 1);
        if (! is_array($row) || array_diff($required, array_keys($row))
            || array_diff(array_keys($row), $required, $optional)) {
            throw new InvalidArgumentException($error);
        }
        foreach ($row as $field => $value) {
            if ($value === null && (in_array($field, $optional, true) || $field === 'national_code')) {
                continue;
            }
            $valid = match ($field) {
                'level' => is_int($value) && $value > 0,
                'aliases' => is_array($value) && array_is_list($value)
                    && array_all($value, static fn ($v) => is_string($v) && trim($v) !== ''),
                'si_factor' => is_string($value) && preg_match('/^\d+(?:\.\d{1,6})?$/D', $value) && (float) $value > 0,
                default => is_string($value) && $value !== '' && $value === trim($value),
            };
            if (! $valid) {
                throw new InvalidArgumentException($error.' field '.$field);
            }
        }
        if (isset($seen[$row['code']])) {
            throw new InvalidArgumentException($error.' duplicate code');
        }
        $seen[$row['code']] = true;
        $batch[] = $row;
        if (count($batch) === 500) {
            $repo->{$method}($batch);
            $batch = [];
        }
    }
    if ($seen === [] || ! $file->eof()) {
        throw new RuntimeException('Empty or incomplete input');
    }
    $repo->{$method}($batch);
    if ($argc === 4) {
        DB::commit();
    } else {
        DB::rollBack();
    }
    printf("%s %s rows=%d sha256=%s\n", $argc === 4 ? 'APPLIED' : 'ROLLED BACK', $key, count($seen), hash_final($hash));
} catch (Throwable $e) {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    fwrite(STDERR, $e instanceof InvalidArgumentException ? $e->getMessage().PHP_EOL : $e::class.PHP_EOL);
    exit(1);
}
