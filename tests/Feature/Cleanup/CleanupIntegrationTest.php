<?php

declare(strict_types=1);

use App\Filament\Pages\CleanupPage;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Repositories\Cleanup\OutboxCleanup;
use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\Handlers\StagedOutbound;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Procurement\Process\Projection\ProjectionFixtures;

test('TTL и немедленный режим удаляют только опубликованный outbox, dry-run не меняет историю', function (): void {
    ['work' => $work] = ProjectionFixtures::workInRun();
    $messages = [];
    foreach (['old', 'fresh', 'pending'] as $name) {
        $event = ProjectionFixtures::transition($work, 'ready');
        $messages[$name] = DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$event->value);
    }
    $messages['old']->update(['published_at' => DB::raw("clock_timestamp() - interval '8 days'")]);
    $messages['fresh']->update(['published_at' => DB::raw('clock_timestamp()')]);

    $pipeline = app(CleanupPipeline::class);
    $key = 'process.outbox';
    expect($pipeline->run([$key])[$key]->eligible)->toBe(1)
        ->and($messages['old']->exists())->toBeTrue()
        ->and(DB::table('cleanup_runs')->count())->toBe(0);
    $pipeline->run([$key], dryRun: false);
    expect($messages['old']->exists())->toBeFalse()->and($messages['fresh']->exists())->toBeTrue();

    $policies = app(CleanupPolicyRepository::class);
    $policies->save($key, CleanupPolicy::from(['retention_mode' => 'immediate'] + $policies->get($key)->toArray()));
    $pipeline->run([$key], dryRun: false);
    expect($messages['fresh']->exists())->toBeFalse()
        ->and($messages['pending']->exists())->toBeTrue()
        ->and(DB::table('cleanup_handler_runs')->where('handler', $key)->count())->toBe(2);
});

test('оператор меняет политику в Filament, аналитик не имеет доступа', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    $this->actingAs($analyst)->get(CleanupPage::getUrl())->assertForbidden();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $this->actingAs($operator);
    Livewire::test(CleanupPage::class)->assertSee('Политики очистки')
        ->call('edit', 'analysis.states')
        ->set('data.interval_minutes', 0)->call('save')->assertHasErrors(['data.interval_minutes'])
        ->set('data.interval_minutes', 7)->set('data.retention_mode', 'immediate')
        ->call('save')->assertHasNoErrors();

    $policy = app(CleanupPolicyRepository::class)->get('analysis.states');
    expect($policy->hours())->toBe(0)->and($policy->interval_minutes)->toBe(7);
});

test('outbox измеряет просрочку отдельно от pending, сохраняет границу TTL и возвращает таймауты', function (): void {
    $now = new DateTimeImmutable('2026-12-18T12:00:00Z');
    $cutoff = $now->modify('-168 hours');
    $outbox = app(OutboxCleanup::class);
    expect($outbox->pressure($now, 168, 1)['lag_seconds'])->toBe(0);

    foreach ([-120, -60, 0, 59, 60, null] as $i => $seconds) {
        DB::table('prc_process_outbox')->insert([
            'message_id' => (string) Str::uuid(), 'dedup_key' => 'cleanup:'.$i,
            'payload' => '{}', 'kind' => 'projection', 'payload_schema_version' => 1,
            'available_at' => $now->modify('-300 seconds')->format('c'),
            'published_at' => $seconds === null ? null : $cutoff->modify("{$seconds} seconds")->format('c'),
        ]);
    }

    $timeouts = app(ProcessTransactionTimeoutRepository::class);
    $before = $timeouts->readLocalTimeouts();
    $pressure = $outbox->pressure($now, 168, 1);
    expect($pressure)->toMatchArray(['lag_seconds' => 120, 'backlog' => 2, 'capped' => false, 'pending_age_seconds' => 300, 'incoming' => 2])
        ->and($outbox->incomingDay($now, 168))->toBe(3);
    $context = new CleanupContext($now, 168, 500, false);
    expect($outbox->batch($context, 200)->deleted)->toBe(2)
        ->and($timeouts->readLocalTimeouts())->toBe($before)
        ->and($outbox->pressure($now, 168, 1)['lag_seconds'])->toBe(0)
        ->and(DB::table('prc_process_outbox')->whereNull('published_at')->count())->toBe(1)
        ->and(DB::table('prc_process_outbox')->whereNotNull('published_at')->count())->toBe(3);
    $this->artisan('cleanup:status')->expectsOutputToContain('pending_age_seconds')->assertSuccessful();
});

test('autovacuum и fillfactor outbox применены к дочерним партициям и шаблону pg_partman, а родитель партиционирован', function (): void {
    $parentKind = DB::scalar("SELECT relkind::text FROM pg_class WHERE oid = 'public.prc_process_outbox'::regclass");
    expect($parentKind)->toBe('p');

    $childOptions = DB::select(<<<'SQL'
        SELECT c.relname, c.reloptions::text AS reloptions
        FROM pg_inherits i
        JOIN pg_class c ON c.oid = i.inhrelid
        WHERE i.inhparent = 'public.prc_process_outbox'::regclass
          AND c.relkind = 'r'
        ORDER BY c.relname
        SQL);

    expect($childOptions)->not->toBeEmpty();
    foreach ($childOptions as $child) {
        expect((string) $child->reloptions)
            ->toContain('autovacuum_vacuum_scale_factor=0.01')
            ->toContain('autovacuum_vacuum_threshold=200')
            ->toContain('autovacuum_vacuum_cost_limit=2000')
            ->toContain('fillfactor=75');
    }

    $templateOptions = DB::scalar("SELECT reloptions::text FROM pg_class WHERE oid = to_regclass('partman.template_public_prc_process_outbox')");
    if ($templateOptions !== null) {
        expect((string) $templateOptions)
            ->toContain('autovacuum_vacuum_scale_factor=0.01')
            ->toContain('autovacuum_vacuum_cost_limit=2000')
            ->toContain('fillfactor=75');
    }
});

test('StagedOutbound пропускает свежие файлы, учитывает dry-run, limit и удаляет только просроченные', function (): void {
    $disk = Storage::disk('local');
    $now = new DateTimeImmutable('2026-12-26T12:00:00Z');
    $fresh = 'outbound/staged/fresh-probe';
    $expiredA = 'outbound/staged/expired-a';
    $expiredB = 'outbound/staged/expired-b';

    $disk->put($fresh, 'fresh');
    $disk->put($expiredA, 'old-a');
    $disk->put($expiredB, 'old-b');
    touch($disk->path($fresh), $now->getTimestamp() - 3600);
    touch($disk->path($expiredA), $now->getTimestamp() - 5 * 3600);
    touch($disk->path($expiredB), $now->getTimestamp() - 6 * 3600);

    $handler = app(StagedOutbound::class);

    $preview = $handler->run(new CleanupContext($now, ttlHours: 2, limit: 10, dryRun: true));
    expect($preview->eligible)->toBe(2)
        ->and($preview->deleted)->toBe(0)
        ->and($disk->exists($fresh))->toBeTrue()
        ->and($disk->exists($expiredA))->toBeTrue()
        ->and($disk->exists($expiredB))->toBeTrue();

    $limited = $handler->run(new CleanupContext($now, ttlHours: 2, limit: 1, dryRun: false));
    expect($limited->deleted)->toBe(1)
        ->and($disk->exists($fresh))->toBeTrue()
        ->and(count($disk->files('outbound/staged')))->toBe(2);

    $rest = $handler->run(new CleanupContext($now, ttlHours: 2, limit: 10, dryRun: false));
    expect($rest->deleted)->toBe(1)
        ->and($disk->exists($fresh))->toBeTrue()
        ->and($disk->exists($expiredA))->toBeFalse()
        ->and($disk->exists($expiredB))->toBeFalse();
});
