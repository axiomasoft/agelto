<?php

declare(strict_types=1);

use App\Filament\Pages\CleanupPage;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Repositories\Cleanup\CleanupPolicyRepository;
use App\Services\Cleanup\CleanupPipeline;
use App\Services\Cleanup\CleanupPolicy;
use Illuminate\Support\Facades\DB;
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
