<?php

declare(strict_types=1);

use App\Repositories\Reference\EisAnalyticsDictionaryRepository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function h1cMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_21_180000_create_eis_analytics_dictionaries.php');

    return $migration;
}

const H1C_TABLES = [
    'ref_okei',
    'ref_oktmo',
    'ref_etp',
    'ref_eis_doc_kinds',
    'ref_eis_requirements',
    'ref_pp615_work_types',
    'ref_budget_levels',
    'ref_okopf',
];

test('создаёт все 8 справочников с ожидаемой схемой, PK, типами и CHECK на ref_etp.aliases', function () {
    $expectedColumns = [
        'ref_okei' => [
            'code' => ['character varying', 10, 'NO'],
            'national_code' => ['text', null, 'YES'],
            'name' => ['text', null, 'NO'],
            'base_unit_code' => ['character varying', 10, 'YES'],
            'si_factor' => ['numeric', null, 'YES'],
        ],
        'ref_oktmo' => [
            'code' => ['character varying', 11, 'NO'],
            'region_code' => ['character', 2, 'NO'],
            'parent_code' => ['character varying', 11, 'YES'],
            'name' => ['text', null, 'NO'],
            'level' => ['smallint', null, 'NO'],
        ],
        'ref_etp' => [
            'code' => ['text', null, 'NO'],
            'name' => ['text', null, 'NO'],
            'url' => ['text', null, 'YES'],
            'aliases' => ['jsonb', null, 'NO'],
        ],
        'ref_eis_doc_kinds' => [
            'code' => ['character varying', 32, 'NO'],
            'name' => ['text', null, 'NO'],
            'canonical_role' => ['text', null, 'NO'],
        ],
        'ref_eis_requirements' => [
            'code' => ['character varying', 32, 'NO'],
            'law' => ['text', null, 'NO'],
            'kind' => ['text', null, 'NO'],
            'name' => ['text', null, 'NO'],
            'normative_ref' => ['text', null, 'YES'],
        ],
        'ref_pp615_work_types' => [
            'code' => ['text', null, 'NO'],
            'name' => ['text', null, 'NO'],
        ],
        'ref_budget_levels' => [
            'code' => ['character varying', 10, 'NO'],
            'name' => ['text', null, 'NO'],
            'group_code' => ['text', null, 'NO'],
        ],
        'ref_okopf' => [
            'code' => ['character varying', 10, 'NO'],
            'name' => ['text', null, 'NO'],
            'group_code' => ['text', null, 'NO'],
        ],
    ];

    foreach ($expectedColumns as $table => $spec) {
        expect(Schema::hasTable($table))->toBeTrue("Ожидалась таблица {$table}");

        $actual = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('table_name', $table)
            ->orderBy('ordinal_position')
            ->get(['column_name', 'data_type', 'character_maximum_length', 'is_nullable', 'numeric_precision', 'numeric_scale'])
            ->keyBy('column_name');

        expect($actual->keys()->all())->toBe(array_keys($spec));

        foreach ($spec as $column => [$dataType, $maxLen, $nullable]) {
            $col = $actual->get($column);
            expect($col->data_type)->toBe($dataType, "{$table}.{$column}");
            expect($col->character_maximum_length)->toBe($maxLen, "{$table}.{$column}");
            expect($col->is_nullable)->toBe($nullable, "{$table}.{$column}");
        }

        $pk = DB::selectOne(
            "SELECT pg_get_constraintdef(k.oid) AS def
             FROM pg_constraint k
             JOIN pg_class c ON c.oid = k.conrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relname = ? AND k.contype = 'p'",
            [$table],
        );
        expect($pk?->def)->toBe('PRIMARY KEY (code)', "{$table} PK");
    }

    $siFactor = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'ref_okei')
        ->where('column_name', 'si_factor')
        ->first(['numeric_precision', 'numeric_scale']);
    expect($siFactor?->numeric_precision)->toBe(18);
    expect($siFactor?->numeric_scale)->toBe(6);

    DB::statement("INSERT INTO ref_etp (code, name) VALUES ('default-check', 'Проверка default')");
    $defaultRow = DB::table('ref_etp')->where('code', 'default-check')->first();
    expect(json_decode((string) $defaultRow?->aliases, true, flags: JSON_THROW_ON_ERROR))->toBe([]);

    expect(function (): void {
        DB::statement("INSERT INTO ref_etp (code, name, aliases) VALUES ('bad-aliases', 'Bad', '{\"a\":1}'::jsonb)");
    })->toThrow(QueryException::class);
});

test('upsert всех 8 справочников идемпотентен, обновляет значения и схлопывает дубли внутри партии', function () {
    $repo = new EisAnalyticsDictionaryRepository;

    // Пустые партии возвращают 0 и не обращаются к БД с некорректным SQL.
    expect($repo->upsertOkei([]))->toBe(0);
    expect($repo->upsertOktmo([]))->toBe(0);
    expect($repo->upsertEtp([]))->toBe(0);
    expect($repo->upsertEisDocKinds([]))->toBe(0);
    expect($repo->upsertEisRequirements([]))->toBe(0);
    expect($repo->upsertPp615WorkTypes([]))->toBe(0);
    expect($repo->upsertBudgetLevels([]))->toBe(0);
    expect($repo->upsertOkopf([]))->toBe(0);

    // ref_okei (включая дубль code внутри одной партии и NULL/numeric(18,6))
    $okeiBatch = [
        ['code' => '006', 'national_code' => 'м', 'name' => 'Метр (черновик)', 'base_unit_code' => '006', 'si_factor' => '1'],
        ['code' => '006', 'national_code' => 'м', 'name' => 'Метр', 'base_unit_code' => '006', 'si_factor' => '1.000000'],
        ['code' => '008', 'national_code' => 'км', 'name' => 'Километр', 'base_unit_code' => '006', 'si_factor' => '1000.000000'],
        ['code' => '796', 'national_code' => 'шт', 'name' => 'Штука'],
    ];
    $repo->upsertOkei($okeiBatch);
    $repo->upsertOkei($okeiBatch);
    expect(DB::table('ref_okei')->count())->toBe(3);
    expect(DB::table('ref_okei')->where('code', '006')->value('name'))->toBe('Метр');
    expect(DB::table('ref_okei')->where('code', '008')->value('si_factor'))->toBe('1000.000000');
    expect(DB::table('ref_okei')->where('code', '796')->value('base_unit_code'))->toBeNull();
    expect(DB::table('ref_okei')->where('code', '796')->value('si_factor'))->toBeNull();

    $repo->upsertOkei([
        ['code' => '008', 'national_code' => 'км', 'name' => 'Километр (обновлён)', 'base_unit_code' => '006', 'si_factor' => '1000.000000'],
    ]);
    expect(DB::table('ref_okei')->count())->toBe(3);
    expect(DB::table('ref_okei')->where('code', '008')->value('name'))->toBe('Километр (обновлён)');

    // ref_oktmo
    $oktmoBatch = [
        ['code' => '45000000', 'region_code' => '77', 'name' => 'Москва', 'level' => 1],
        ['code' => '45301000', 'region_code' => '77', 'parent_code' => '45000000', 'name' => 'ЦАО', 'level' => 2],
    ];
    $repo->upsertOktmo($oktmoBatch);
    $repo->upsertOktmo($oktmoBatch);
    expect(DB::table('ref_oktmo')->count())->toBe(2);
    expect(DB::table('ref_oktmo')->where('code', '45000000')->value('parent_code'))->toBeNull();
    expect(DB::table('ref_oktmo')->where('code', '45301000')->value('region_code'))->toBe('77');
    $repo->upsertOktmo([
        ['code' => '45301000', 'region_code' => '77', 'parent_code' => '45000000', 'name' => 'ЦАО г. Москвы', 'level' => 2],
    ]);
    expect(DB::table('ref_oktmo')->count())->toBe(2);
    expect(DB::table('ref_oktmo')->where('code', '45301000')->value('name'))->toBe('ЦАО г. Москвы');

    // ref_etp
    $etpBatch = [
        ['code' => 'SBER_AST', 'name' => 'Сбербанк-АСТ', 'url' => 'https://www.sberbank-ast.ru', 'aliases' => ['СберАСТ', 'SBER']],
        ['code' => 'RTS_TENDER', 'name' => 'РТС-тендер'],
    ];
    $repo->upsertEtp($etpBatch);
    $repo->upsertEtp($etpBatch);
    expect(DB::table('ref_etp')->count())->toBe(2);
    $sberAliases = DB::table('ref_etp')->where('code', 'SBER_AST')->value('aliases');
    expect(json_decode((string) $sberAliases, true, flags: JSON_THROW_ON_ERROR))->toBe(['СберАСТ', 'SBER']);
    $rtsRow = DB::table('ref_etp')->where('code', 'RTS_TENDER')->first();
    expect($rtsRow?->url)->toBeNull();
    expect(json_decode((string) $rtsRow?->aliases, true, flags: JSON_THROW_ON_ERROR))->toBe([]);

    // ref_eis_doc_kinds
    $docKindsBatch = [
        ['code' => 'MRJ', 'name' => 'Обоснование НМЦК', 'canonical_role' => 'nmck_justification'],
        ['code' => 'MRJ', 'name' => 'Обоснование НМЦК (акт.)', 'canonical_role' => 'nmck_justification'],
    ];
    $repo->upsertEisDocKinds($docKindsBatch);
    $repo->upsertEisDocKinds($docKindsBatch);
    expect(DB::table('ref_eis_doc_kinds')->count())->toBe(1);
    expect(DB::table('ref_eis_doc_kinds')->where('code', 'MRJ')->value('name'))->toBe('Обоснование НМЦК (акт.)');

    // ref_eis_requirements
    $reqBatch = [
        ['code' => 'SMP', 'law' => '44-ФЗ', 'kind' => 'advantage', 'name' => 'Преимущество СМП и СОНКО', 'normative_ref' => 'ч. 3 ст. 30 44-ФЗ'],
        ['code' => 'E_REQ', 'law' => '44-ФЗ', 'kind' => 'requirement', 'name' => 'Единые требования'],
    ];
    $repo->upsertEisRequirements($reqBatch);
    $repo->upsertEisRequirements($reqBatch);
    expect(DB::table('ref_eis_requirements')->count())->toBe(2);
    expect(DB::table('ref_eis_requirements')->where('code', 'E_REQ')->value('normative_ref'))->toBeNull();

    // ref_pp615_work_types
    $workBatch = [
        ['code' => 'roof', 'name' => 'Ремонт крыши'],
    ];
    $repo->upsertPp615WorkTypes($workBatch);
    $repo->upsertPp615WorkTypes($workBatch);
    expect(DB::table('ref_pp615_work_types')->count())->toBe(1);
    $repo->upsertPp615WorkTypes([
        ['code' => 'roof', 'name' => 'Капитальный ремонт крыши'],
    ]);
    expect(DB::table('ref_pp615_work_types')->where('code', 'roof')->value('name'))->toBe('Капитальный ремонт крыши');

    // ref_budget_levels
    $budgetBatch = [
        ['code' => '01', 'name' => 'Федеральный бюджет', 'group_code' => 'federal'],
    ];
    $repo->upsertBudgetLevels($budgetBatch);
    $repo->upsertBudgetLevels($budgetBatch);
    expect(DB::table('ref_budget_levels')->count())->toBe(1);

    // ref_okopf
    $okopfBatch = [
        ['code' => '75103', 'name' => 'Федеральные государственные бюджетные учреждения', 'group_code' => 'budget'],
    ];
    $repo->upsertOkopf($okopfBatch);
    $repo->upsertOkopf($okopfBatch);
    expect(DB::table('ref_okopf')->count())->toBe(1);
});

test('миграция обратима: down() удаляет все 8 таблиц, повторный up() восстанавливает их', function () {
    $migration = h1cMigration();

    $migration->down();
    foreach (H1C_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Таблица {$table} должна быть удалена в down()");
    }

    $migration->up();
    foreach (H1C_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Таблица {$table} должна быть восстановлена в up()");
    }

    $repo = new EisAnalyticsDictionaryRepository;
    $repo->upsertPp615WorkTypes([['code' => 'facade', 'name' => 'Ремонт фасада']]);
    expect(DB::table('ref_pp615_work_types')->where('code', 'facade')->value('name'))->toBe('Ремонт фасада');
});

test('ОКЕИ допускает отсутствующее национальное обозначение без подстановки международного', function (): void {
    (new EisAnalyticsDictionaryRepository)->upsertOkei([
        ['code' => '017', 'national_code' => null, 'name' => 'Гектометр'],
    ]);

    expect(DB::table('ref_okei')->where('code', '017')->sole()->national_code)->toBeNull();
});
