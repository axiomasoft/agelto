<?php

declare(strict_types=1);

use BrowseHub\Infrastructure\Eloquent\ProfileBinding;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Database\Seeders\BrowseHubProfilesSeeder;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\LlmWorkspaceAccountsSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('BrowseHubProfilesSeeder идемпотентен, не удаляет чужие записи и сохраняет правки оператора', function (): void {
    // Без зарегистрированной воркстанции сидер не создаёт фиктивных token_hash.
    (new BrowseHubProfilesSeeder)->run();
    expect(Workstation::query()->count())->toBe(0)
        ->and(ProfileBinding::query()->count())->toBe(0);

    $ws = Workstation::query()->create([
        'id' => (string) Str::uuid7(),
        'name' => BrowseHubProfilesSeeder::DEFAULT_WORKSTATION_NAME,
        'route_pool_key' => 'eis.audit',
        'token_hash' => hash('sha256', 'test-workstation-token-only'),
        'enabled' => true,
        'capabilities' => [],
    ]);

    $custom = ProfileBinding::query()->create([
        'id' => (string) Str::uuid7(),
        'workstation_id' => $ws->id,
        'namespace' => 'custom',
        'profile_name' => 'operator-custom-profile',
        'metadata' => ['owner' => 'operator'],
        'auto_managed' => true,
        'binding_revision' => 3,
        'apply_status' => 'applied',
    ]);

    (new BrowseHubProfilesSeeder)->run();
    expect(ProfileBinding::query()->where('workstation_id', $ws->id)->count())
        ->toBe(count(BrowseHubProfilesSeeder::PROFILES) + 1);

    // Правка оператора на одном из сидированных профилей должна сохраниться при повторном запуске.
    ProfileBinding::query()
        ->where('workstation_id', $ws->id)
        ->where('profile_name', 'direct-local')
        ->update(['namespace' => 'custom_ns']);

    (new BrowseHubProfilesSeeder)->run();

    expect(ProfileBinding::query()->where('workstation_id', $ws->id)->count())
        ->toBe(count(BrowseHubProfilesSeeder::PROFILES) + 1)
        ->and(ProfileBinding::query()->whereKey($custom->id)->exists())->toBeTrue()
        ->and(ProfileBinding::query()->where('workstation_id', $ws->id)->where('profile_name', 'direct-local')->sole()->namespace)
        ->toBe('custom_ns');
});

test('LlmWorkspaceAccountsSeeder и PromptSeeder идемпотентны и не удаляют чужие записи', function (): void {
    $this->seed(LlmCatalogSeeder::class);
    $this->seed(PromptSeeder::class);
    $promptCountFirst = DB::table('llm_prompts')->count();
    expect($promptCountFirst)->toBeGreaterThanOrEqual(11);

    $this->seed(LlmWorkspaceAccountsSeeder::class);
    $accountsFirst = LlmAccount::query()->count();
    $targetsFirst = ExecutionTarget::query()->count();
    expect($accountsFirst)->toBe(3)
        ->and($targetsFirst)->toBe(8);

    // Операторская правка не должна затираться.
    LlmAccount::query()->where('label', 'openai-estimates')->update(['max_concurrency' => 12]);

    $this->seed(LlmWorkspaceAccountsSeeder::class);
    $this->seed(PromptSeeder::class);

    expect(LlmAccount::query()->count())->toBe($accountsFirst)
        ->and(ExecutionTarget::query()->count())->toBe($targetsFirst)
        ->and(DB::table('llm_prompts')->count())->toBe($promptCountFirst)
        ->and(LlmAccount::query()->where('label', 'openai-estimates')->sole()->max_concurrency)->toBe(12);
});

test('сидеры справочников не содержат секретов, API-ключей и вызовов truncate', function (): void {
    $files = [
        database_path('seeders/LlmCatalogSeeder.php'),
        database_path('seeders/LlmWorkspaceAccountsSeeder.php'),
        database_path('seeders/BrowseHubProfilesSeeder.php'),
        database_path('seeders/PromptSeeder.php'),
    ];

    foreach ($files as $file) {
        $content = (string) file_get_contents($file);
        expect($content)->not->toMatch('/->truncate\s*\(|\bTRUNCATE\s+(TABLE\s+)?[a-z_]+/i')
            ->and($content)->not->toMatch('/\bsk-[A-Za-z0-9_-]{20,}/')
            ->and($content)->not->toMatch('/AIza[0-9A-Za-z_-]{30,}/')
            ->and($content)->not->toContain('BEGIN PRIVATE KEY');
    }
});
