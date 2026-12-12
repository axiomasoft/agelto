<?php

declare(strict_types=1);

use App\Actions\Procurement\Estimate\ReviewEstimatePatch;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\User;
use App\Services\Procurement\Extraction\Overlay\EstimatePatchOverlayService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

pest()->group('analysis-execution');

test('estimate corrections replay in order without overwriting the original or accepting stale revisions', function (): void {
    $actor = User::factory()->create();
    $estimate = Estimate::factory()->create(['total_amount' => '10.00']);
    $review = app(ReviewEstimatePatch::class);
    $first = $review->read($estimate);
    $json = '[{"op":"replace","path":"/total_amount","value":"25.00"}]';
    $save = fn (User $user) => $review->save($estimate, $user, $first['hash'], 0, $json, 'Сверено с оригиналом');
    expect(fn () => $save($actor))->toThrow(AuthorizationException::class);
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);
    $save($admin);
    expect(fn () => $save($admin))->toThrow(InvalidArgumentException::class, 'Смета уже изменилась');
    $second = $review->read($estimate->refresh());
    expect($second['revision'])->toBe(1)
        ->and($second['current']['total_amount'])->toBe('25.00')
        ->and($second['original'])->toBe($first['original']);
    $bad = '[{"op":"remove","path":"/total_amount"},{"op":"test","path":"/ordinal","value":-1}]';
    expect(fn () => $review->save($estimate, $admin, $second['hash'], 1, $bad, 'Сверка'))->toThrow(InvalidArgumentException::class);
    $review->save($estimate, $admin, $second['hash'], 1, '[{"op":"replace","path":"/total_amount","value":"20.75"}]', 'Округление');
    $final = $review->read($estimate);
    expect($final['history'])->toHaveCount(2)->and($final['history'][1])->toContain('Округление')
        ->and($final['current']['total_amount'])->toBe('20.75')->and($final['original'])->toBe($first['original']);
});

test('review opens a comparison and persists the correction from the estimate page', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(SuperAdminRole::class);
    $this->actingAs($actor);
    $estimate = Estimate::factory()->create();
    Livewire::test(ViewEstimate::class, ['record' => $estimate->getRouteKey()])
        ->mountAction('reviewEstimate')
        ->assertActionDataSet(['revision' => 0])
        ->setActionData(['operations' => '[{"op":"replace","path":"/total_amount","value":"3.40"}]', 'reason' => 'Акт'])
        ->callMountedAction()->assertHasNoActionErrors();
    expect(app(ReviewEstimatePatch::class)->read($estimate)['current']['total_amount'])->toBe('3.40');
});

test('patch inserts list elements, checks pointers and distinguishes null from a missing value', function (): void {
    $overlay = new EstimatePatchOverlayService;
    $raw = ['a/b' => [1, 3]];
    $op = ['op' => 'add', 'path' => '/a~1b/1'];
    expect($overlay->apply($raw, [$op + ['value' => 2]])['a/b'])->toBe([1, 2, 3])
        ->and(fn () => $overlay->apply($raw, [$op]))->toThrow(InvalidArgumentException::class);
    foreach (['/a~1b/3', '/a~1b/01', '/a~3b'] as $path) {
        expect(fn () => $overlay->apply($raw, [['op' => 'add', 'path' => $path, 'value' => null]]))->toThrow(InvalidArgumentException::class);
    }
});
