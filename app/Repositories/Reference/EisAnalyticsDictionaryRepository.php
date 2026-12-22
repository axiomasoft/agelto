<?php

declare(strict_types=1);

namespace App\Repositories\Reference;

use Illuminate\Support\Facades\DB;

/**
 * Идемпотентная загрузка (upsert) аналитических справочников ЕИС (`ref_*`).
 *
 * Повторный вызов с теми же кодами безопасен; дубликаты `code` внутри одной
 * партии схлопываются по принципу «последняя запись побеждает», чтобы не вызывать
 * ошибку PostgreSQL 21000 при `ON CONFLICT DO UPDATE`.
 */
final readonly class EisAnalyticsDictionaryRepository
{
    private const int CHUNK_SIZE = 500;

    /**
     * @param  list<array{
     *     code: string,
     *     national_code: string|null,
     *     name: string,
     *     base_unit_code?: string|null,
     *     si_factor?: string|int|float|null,
     * }>  $rows
     */
    public function upsertOkei(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $siFactor = $row['si_factor'] ?? null;
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'national_code' => $row['national_code'],
                'name' => $row['name'],
                'base_unit_code' => $row['base_unit_code'] ?? null,
                'si_factor' => $siFactor === null ? null : (string) $siFactor,
            ];
        }

        return $this->upsertByCode(
            'ref_okei',
            array_values($normalized),
            ['national_code', 'name', 'base_unit_code', 'si_factor'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     region_code: string,
     *     parent_code?: string|null,
     *     name: string,
     *     level: int,
     * }>  $rows
     */
    public function upsertOktmo(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'region_code' => $row['region_code'],
                'parent_code' => $row['parent_code'] ?? null,
                'name' => $row['name'],
                'level' => $row['level'],
            ];
        }

        return $this->upsertByCode(
            'ref_oktmo',
            array_values($normalized),
            ['region_code', 'parent_code', 'name', 'level'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     name: string,
     *     url?: string|null,
     *     aliases?: list<string>,
     * }>  $rows
     */
    public function upsertEtp(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $aliases = $row['aliases'] ?? [];
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'url' => $row['url'] ?? null,
                'aliases' => json_encode(
                    $aliases,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ),
            ];
        }

        return $this->upsertByCode(
            'ref_etp',
            array_values($normalized),
            ['name', 'url', 'aliases'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     name: string,
     *     canonical_role: string,
     * }>  $rows
     */
    public function upsertEisDocKinds(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'canonical_role' => $row['canonical_role'],
            ];
        }

        return $this->upsertByCode(
            'ref_eis_doc_kinds',
            array_values($normalized),
            ['name', 'canonical_role'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     law: string,
     *     kind: string,
     *     name: string,
     *     normative_ref?: string|null,
     * }>  $rows
     */
    public function upsertEisRequirements(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'law' => $row['law'],
                'kind' => $row['kind'],
                'name' => $row['name'],
                'normative_ref' => $row['normative_ref'] ?? null,
            ];
        }

        return $this->upsertByCode(
            'ref_eis_requirements',
            array_values($normalized),
            ['law', 'kind', 'name', 'normative_ref'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     name: string,
     * }>  $rows
     */
    public function upsertPp615WorkTypes(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'name' => $row['name'],
            ];
        }

        return $this->upsertByCode(
            'ref_pp615_work_types',
            array_values($normalized),
            ['name'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     name: string,
     *     group_code: string,
     * }>  $rows
     */
    public function upsertBudgetLevels(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'group_code' => $row['group_code'],
            ];
        }

        return $this->upsertByCode(
            'ref_budget_levels',
            array_values($normalized),
            ['name', 'group_code'],
        );
    }

    /**
     * @param  list<array{
     *     code: string,
     *     name: string,
     *     group_code: string,
     * }>  $rows
     */
    public function upsertOkopf(array $rows): int
    {
        $normalized = [];
        foreach ($rows as $row) {
            $normalized[$row['code']] = [
                'code' => $row['code'],
                'name' => $row['name'],
                'group_code' => $row['group_code'],
            ];
        }

        return $this->upsertByCode(
            'ref_okopf',
            array_values($normalized),
            ['name', 'group_code'],
        );
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @param  list<string>  $updateColumns
     */
    private function upsertByCode(string $table, array $rows, array $updateColumns): int
    {
        if ($rows === []) {
            return 0;
        }

        $affected = 0;
        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            $affected += DB::table($table)->upsert($chunk, ['code'], $updateColumns);
        }

        return $affected;
    }
}
