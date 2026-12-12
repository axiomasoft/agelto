<?php

declare(strict_types=1);

use App\Http\Controllers\Procurement\LegacyDesktopV1CompatibilityController;
use App\Http\Middleware\ObserveDesktopTraffic;
use App\Services\Procurement\BrowseHub\LegacyDesktopMetrics;
use App\Services\Procurement\BrowseHub\LegacyDesktopWindow;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config()->set('cache.limiter', 'array');
    config()->set('cache.stores.file', ['driver' => 'array']);
    Cache::forgetDriver('file');
});

test('все старые HTTP-маршруты учитываются до проверки авторизации', function (string $route, string $path): void {
    $before = LegacyDesktopV1CompatibilityController::metricCount($route) ?? 0;
    $uri = '/api/desktop/v1/'.str_replace('{task}', 'a93a9a94-833e-4a14-8aa1-13b8d7694afe', $path);
    $request = Request::create($uri, $route === 'config' ? 'GET' : 'POST');
    $matched = Route::getRoutes()->match($request);
    $request->setRouteResolver(static fn () => $matched);
    expect($matched->gatherMiddleware())->toContain(ObserveDesktopTraffic::class);
    app(ObserveDesktopTraffic::class)->handle($request, static fn () => new Response('', 401));

    expect(LegacyDesktopV1CompatibilityController::metricCount($route))->toBe($before + 1);
})->with([
    ['config', 'config'],
    ['ack', 'ack'],
    ['downloads.next', 'downloads/next'],
    ['downloads.heartbeat', 'downloads/{task}/heartbeat'],
    ['downloads.fail', 'downloads/{task}/fail'],
    ['downloads.upload', 'downloads/{task}/upload'],
    ['downloads.multipart.start', 'downloads/{task}/multipart/start'],
    ['downloads.multipart.complete', 'downloads/{task}/multipart/complete'],
]);

test('RPC до авторизации учитывается отдельно от HTTP и нового пространства имён', function (): void {
    $metrics = app(LegacyDesktopMetrics::class);
    foreach (['desktop:config', 'desktop:next', 'desktop:unknown', 'browsehub:config'] as $method) {
        $this->postJson('/api/desktop/v1/centrifugo/rpc', ['method' => $method])->assertForbidden();
    }

    expect($metrics->count('centrifugo.rpc'))->toBe(3)
        ->and($metrics->count('desktop:config'))->toBe(1)
        ->and($metrics->count('desktop:next'))->toBe(1)
        ->and($metrics->count('desktop:other'))->toBe(1)
        ->and($metrics->count('config'))->toBeNull()
        ->and($metrics->count(LegacyDesktopWindow::TRAFFIC))->toBeNull();
});

test('недоступность хранилища не выдаётся за нулевой счётчик', function (): void {
    $metrics = app(LegacyDesktopMetrics::class);
    config()->set('cache.limiter', 'missing-observation-store');
    $metrics->record('config');
    expect($metrics->count('config'))->toBeNull()
        ->and($metrics->observe(true))->toBe(['status' => 'unavailable', 'legacy_delta' => null]);
});

test('сброс, перезапуск, ошибка записи и пропуск тика обнуляют длительность', function (): void {
    $window = new LegacyDesktopWindow;
    $totals = ['config' => 3, LegacyDesktopWindow::TRAFFIC => 1];
    $window->sample(0, $totals, 'one', null, false);
    $totals['config'] = 1;
    expect($window->sample(60, $totals, 'one', null, false)['last_interruption'])->toBe('reset')
        ->and($window->sample(120, $totals, 'two', null, false)['last_interruption'])->toBe('restart')
        ->and($window->sample(180, $totals, 'two', 'unavailable:a', false)['last_interruption'])->toBe('unavailable')
        ->and($window->sample(240, $totals, 'two', 'reset:b', false)['last_interruption'])->toBe('reset');
    $gap = $window->sample(360, $totals, 'two', 'reset:b', false);
    expect($gap['last_interruption'])->toBe('gap')
        ->and($gap['observed_seconds'])->toBe(0)
        ->and($gap['status'])->toBe('incomplete');
});

test('за полные сутки проверяется прирост и присутствие штатного трафика', function (): void {
    $window = new LegacyDesktopWindow;
    $totals = ['config' => 100, LegacyDesktopWindow::TRAFFIC => 99];
    for ($minute = 0; $minute < 1440; $minute++) {
        $report = $window->sample($minute * 60, $totals, 'one', null, false);
    }
    expect($report['status'])->toBe('incomplete')
        ->and($window->sample(86400, $totals, 'one', null, false)['status'])->toBe('no_traffic');
    $window = LegacyDesktopWindow::restore($window->state());
    $totals[LegacyDesktopWindow::TRAFFIC]++;
    $report = $window->sample(86460, $totals, 'one', null, false);
    expect($report['legacy_delta']['config'])->toBe(0)
        ->and($report['observed_seconds'])->toBe(86400)
        ->and($report['status'])->toBe('verify_stations');
    $totals['config']++;
    $report = $window->sample(86520, $totals, 'one', null, false);
    expect($report['legacy_delta']['config'])->toBe(1)
        ->and($report['status'])->toBe('legacy_traffic');
});
