<?php

declare(strict_types=1);

use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\User;
use ControLlm\Filament\Resources\Prompts\Pages\ListPrompts;
use ControLlm\Filament\Resources\Prompts\Pages\ViewPrompt;
use Database\Factories\Llm\PromptFactory;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {

    $user = User::factory()->create();
    $user->assignRole(SuperAdminRole::class);
    actingAs($user);
});

test('список промтов показывает идентифицирующие колонки', function (): void {
    $prompt = PromptFactory::new()->create([
        'scope_key' => 'estimate',
        'key' => 'estimate-rows',
        'step' => 'extraction:rows',
        'version' => 3,
        'priority' => 10,
        'is_protected' => true,
    ]);

    Livewire::test(ListPrompts::class)
        ->assertCanSeeTableRecords([$prompt])
        ->assertSee('Область действия')
        ->assertSee('Ключ')
        ->assertSee('Шаг')
        ->assertSee('Защита');
});

test('список промтов фильтруется по ключу шагу типу и признакам', function (): void {
    $expected = PromptFactory::new()->create([
        'scope_key' => 'estimate',
        'key' => 'estimate-rows',
        'step' => 'extraction:rows',
        'is_active' => true,
        'is_protected' => true,
    ]);
    $other = PromptFactory::new()->create([
        'scope_key' => 'protocol',
        'key' => 'protocol-screening',
        'step' => 'screening:classify',
        'is_active' => false,
        'is_protected' => false,
    ]);

    Livewire::test(ListPrompts::class)
        ->filterTable('key', $expected->key)
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other])
        ->filterTable('key', null)
        ->filterTable('step', $expected->step)
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other])
        ->filterTable('step', null)
        ->filterTable('scope_key', $expected->scope_key)
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other])
        ->filterTable('scope_key', null)
        ->filterTable('is_active', 'true')
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other])
        ->filterTable('is_active', null)
        ->filterTable('is_protected', 'true')
        ->assertCanSeeTableRecords([$expected])
        ->assertCanNotSeeTableRecords([$other]);
});

test('карточка показывает полное тело и все версии одной пары', function (): void {
    $first = PromptFactory::new()->create([
        'scope_key' => 'estimate',
        'key' => 'estimate-rows',
        'step' => 'extraction:rows',
        'version' => 1,
        'content' => "Первая строка\nВторая строка",
        'is_protected' => true,
    ]);
    $second = PromptFactory::new()->create([
        'scope_key' => 'estimate',
        'key' => $first->key,
        'step' => 'extraction:rows',
        'version' => 2,
        'content' => 'Полное новое тело промта',
        'is_protected' => true,
    ]);

    Livewire::test(ViewPrompt::class, ['record' => $second->getKey()])
        ->assertSee('Полное новое тело промта')
        ->assertSee('История версий')
        ->assertSee('Версия')
        ->assertSee('Каноническая');
});
