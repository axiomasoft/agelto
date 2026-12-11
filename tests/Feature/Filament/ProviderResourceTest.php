<?php

declare(strict_types=1);

use ControLlm\Filament\Resources\Providers\Pages\ListProviders;
use App\Guards\Admin\Roles\SuperAdminRole;
use ControLlm\Infrastructure\Eloquent\Provider;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $user = User::factory()->create();
    $user->assignRole(SuperAdminRole::class);

    actingAs($user);
});

test('список провайдеров показывает код, драйвер и адрес подключения', function (): void {
    $provider = Provider::factory()->create([
        'code' => 'reserve-gemini',
        'driver' => 'gemini',
        'base_url' => 'https://generativelanguage.googleapis.com',
    ]);

    Livewire::test(ListProviders::class)
        ->assertCanSeeTableRecords([$provider])
        ->assertTableColumnStateSet('code', 'reserve-gemini', record: $provider)
        ->assertTableColumnStateSet('driver', 'gemini', record: $provider)
        ->assertTableColumnStateSet('base_url', 'https://generativelanguage.googleapis.com', record: $provider);
});
