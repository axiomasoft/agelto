<?php

declare(strict_types=1);

use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Models\Procurement\Health\PlatformCheck;
use App\Models\Procurement\Platform\Platform;
use Illuminate\Support\Facades\Http;

test('команда записывает по строке на каждую проверку', function (): void {
    Http::fake();
    Platform::factory()->create(['code' => 'eis']);

    $this->artisan('process:diagnose', ['platform' => 'eis'])->assertExitCode(0);

    expect(PlatformCheck::query()->count())->toBe(4)
        ->and(PlatformCheck::query()->get()->pluck('check_kind')->map->value->sort()->values()->all())->toBe([
            PlatformCheckKind::CardParse->value,
            PlatformCheckKind::EstimateFields->value,
            PlatformCheckKind::ListingFilter->value,
            PlatformCheckKind::ListingShape->value,
        ]);
    // Diagnostics are passive: they replay stored evidence and never call the platform.
    Http::assertNothingSent();
});

test('dry-run команды не записывает историю', function (): void {
    Platform::factory()->create(['code' => 'eis']);

    $this->artisan('process:diagnose', ['platform' => 'eis', '--dry-run' => true])->assertExitCode(0);

    expect(PlatformCheck::query()->count())->toBe(0);
});
