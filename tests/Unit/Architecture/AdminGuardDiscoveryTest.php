<?php

declare(strict_types=1);

use App\Guards\Admin\AdminGuardPanelProvider;
use App\Guards\Admin\Permissions\Llm\PromptPermission;
use App\Guards\Admin\Policies\Llm\PromptPolicy;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use AzGuard\AzGuard;
use AzGuard\Panels\Internal\PanelRecipe;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Policies\PolicyFor;
use AzGuard\Sources\Folder\Internal\PanelDiscovery;
use Symfony\Component\Finder\Finder;

test('AzGuard обнаруживает доменные права admin, роли и решения по промтам', function (): void {
    $recipe = new PanelRecipe(AdminGuardPanelProvider::getId());
    $recipe->setProvider(AdminGuardPanelProvider::class);
    (new AdminGuardPanelProvider(app()))->panel(new PanelBuilder($recipe));
    $catalog = PanelDiscovery::resolve($recipe, app(), null);

    expect($catalog->enums)->toHaveCount(32)
        ->and($catalog->definitions)->toHaveCount(252)
        ->and($catalog->roles)->toEqualCanonicalizing([AnalystRole::class, OperatorRole::class, SuperAdminRole::class]);

    $compiled = app(AzGuard::class)->panel('admin')->catalog();
    foreach ($catalog->definitions as $row) {
        $domain = match (true) {
            str_starts_with($row['resource_model'] ?? '', 'ControLlm\\') => 'Llm',
            str_starts_with($row['resource_model'] ?? '', 'App\Models\\') => explode('\\', $row['resource_model'])[2],
            str_ends_with($row['case']['enum'], '\ProcessControlPermission') => 'Procurement',
            default => 'System',
        };
        expect($row['case']['enum'])->toStartWith("App\\Guards\\Admin\\Permissions\\{$domain}\\")
            ->and($row['group'])->toBe($domain)
            ->and($compiled->get($row['local'])->case)->toBe(constant($row['case']['enum'].'::'.$row['case']['name']));
    }

    foreach ($catalog->roles as $role) {
        foreach (app($role)->permissions() as $permission) {
            expect($compiled->keyOf($permission)->local())->toBe($permission->value);
        }
    }

    expect(array_column($catalog->bindings, 'method'))->toEqualCanonicalizing(['update', 'delete', 'restore', 'forceDelete', 'replicate']);
    foreach ($catalog->bindings as $binding) {
        expect($binding['policy'])->toBe(PromptPolicy::class)
            ->and($binding['permission'])->toBe(['enum' => PromptPermission::class, 'name' => ucfirst($binding['method'])]);
    }

    $cached = PanelDiscovery::resolve($recipe, app(), $catalog->cache());
    expect($cached->fromCache)->toBeTrue()
        ->and($cached->definitions)->toBe($catalog->definitions)
        ->and($cached->bindings)->toBe($catalog->bindings);
});

test('каждая конкретная политика admin явно указывает enum в одноимённой группе', function (): void {
    $policies = Finder::create()->files()->in(app_path('Guards/Admin/Policies'))->name('*.php');
    $concrete = [];

    foreach ($policies as $file) {
        $group = $file->getRelativePath();
        expect($group)->not->toBeEmpty()->not->toContain('/');
        $policy = new ReflectionClass("App\\Guards\\Admin\\Policies\\{$group}\\".$file->getBasename('.php'));
        if ($policy->isAbstract()) {
            continue;
        }

        $concrete[] = $policy->getShortName();
        $attributes = $policy->getAttributes(PolicyFor::class);
        $enum = "App\\Guards\\Admin\\Permissions\\{$group}\\".$file->getBasename('Policy.php').'Permission';
        expect($attributes)->toHaveCount(1)
            ->and($attributes[0]->newInstance()->permissions)->toBe($enum)
            ->and(enum_exists($enum))->toBeTrue();
    }

    expect($concrete)->toEqualCanonicalizing(['AnalysisPolicy', 'EstimatePolicy', 'FixturePolicy', 'PromptPolicy']);
});
