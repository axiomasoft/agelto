<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test('при конфликте лотов откат сохраняет уникальность, а повтор убирает невалидный индекс', function (): void {
    $schema = 'bid_swap_'.bin2hex(random_bytes(6));
    $path = DB::scalar('SHOW search_path');
    $timeout = DB::scalar('SHOW lock_timeout');
    $migration = require database_path('migrations/2026_12_21_140000_update_prc_bids_lot_unique_indexes.php');
    DB::statement("CREATE SCHEMA {$schema}");
    try {
        DB::statement("SET search_path TO {$schema}");
        DB::statement('CREATE TABLE prc_bids (procurement_id int, lot_id int, protocol_id int, organization_id int, participant_ordinal int)');
        $migration->up();
        DB::statement('INSERT INTO prc_bids VALUES (1, 1, 1, NULL, 5), (1, 2, 1, NULL, 5)');
        expect(fn () => $migration->down())->toThrow(QueryException::class, '23505');

        $invalid = static fn (): int => (int) DB::scalar("SELECT count(*) FROM pg_index WHERE indrelid = 'prc_bids'::regclass AND NOT indisvalid");
        expect($invalid())->toBe(1)
            ->and(DB::scalar('SHOW lock_timeout'))->toBe($timeout)
            ->and(fn () => DB::statement('INSERT INTO prc_bids VALUES (1, 1, 1, NULL, 5)'))->toThrow(QueryException::class, '23505');

        DB::statement('DELETE FROM prc_bids WHERE lot_id = 2');
        $migration->down();
        expect($invalid())->toBe(0)
            ->and(fn () => DB::statement('INSERT INTO prc_bids VALUES (1, 2, 1, NULL, 5)'))->toThrow(QueryException::class, '23505');

        $migration->up();
        DB::statement('INSERT INTO prc_bids VALUES (1, 2, 1, NULL, 5)');
        expect(DB::table('pg_indexes')->where('schemaname', $schema)->orderBy('indexname')->pluck('indexname')->all())
            ->toBe(['prc_bids_anonymous_participant_unique', 'prc_bids_identified_participant_unique']);
    } finally {
        DB::selectOne("SELECT set_config('search_path', ?, false)", [$path]);
        DB::statement("DROP SCHEMA {$schema} CASCADE");
    }
});
