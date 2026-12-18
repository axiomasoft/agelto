<?php

declare(strict_types=1);

use AzGuard\AzGuard;
use AzGuard\Filament\Concerns\AuthorizesPage;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Route;

test('admin регистрирует все страницы, включая плагины и скрытые страницы ресурсов, с проверкой доступа', function (): void {
    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);
    Filament::bootCurrentPanel();
    app(AzGuard::class)->panel('admin')->catalog();

    $pages = $panel->getPages();
    foreach ($pages as $page) {
        if (str_starts_with($page, 'App\\')) {
            expect(class_uses_recursive($page), $page)->toContain(AuthorizesPage::class);
        }
        expect($page::canAccess(), $page)->toBeFalse();
    }

    foreach ($panel->getResources() as $resource) {
        if (str_starts_with($resource, 'App\\')) {
            expect(class_uses_recursive($resource), $resource)->toContain(AuthorizesResource::class);
        }
        expect($resource::getPages(), $resource)->not->toBeEmpty();
        expect($resource::canAccess(), $resource)->toBeFalse();
        foreach ($resource::getPages() as $key => $registration) {
            $page = $registration->getPage();
            expect($page::getResource())->toBe($resource)
                ->and($page::getResourcePageName())->toBe($key);
            $pages[] = $page;
        }
    }

    $registered = [];
    foreach (Route::getRoutes() as $route) {
        if (str_starts_with((string) $route->getName(), 'filament.admin.') && is_subclass_of($route->getControllerClass(), Page::class)) {
            $registered[$route->getName()] = $route->getControllerClass();
        }
    }
    expect($registered)->not->toBeEmpty()->toHaveCount(count($pages));
    foreach ($pages as $page) {
        expect($registered[$page::getRouteName($panel)] ?? null)->toBe($page);
    }
});
