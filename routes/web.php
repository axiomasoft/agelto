<?php

declare(strict_types=1);

use App\Http\Controllers\Documentation\PrivateDocumentationController;
use App\Http\Controllers\Procurement\LegacyDesktopV1CompatibilityController;
use App\Http\Middleware\EnforceJsonDepthMiddleware;
use App\Http\Middleware\ObserveDesktopTraffic;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWebhookController;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

Authenticate::redirectUsing(fn (): string => route(name: 'filament.admin.auth.login'));

Route::get('/', function () {
    return view('welcome');
});

Route::match(['GET', 'HEAD'], 'documentation/{path?}', PrivateDocumentationController::class)
    ->where('path', '.*')
    ->middleware(['auth', AuthenticateSession::class])
    ->name('documentation.show');

Route::match(['GET', 'HEAD'], 'admin/documentation/{path?}', PrivateDocumentationController::class)
    ->where('path', '.*')
    ->middleware(['auth', AuthenticateSession::class])
    ->name('admin.documentation.show');

Route::prefix('api/desktop/v1')
    ->middleware([ObserveDesktopTraffic::class, EnforceJsonDepthMiddleware::class, 'throttle:240,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::get('config', [LegacyDesktopV1CompatibilityController::class, 'config'])->name('desktop.v1.config');
        Route::post('ack', [LegacyDesktopV1CompatibilityController::class, 'ack'])->name('desktop.v1.ack');
        Route::post('downloads/next', [LegacyDesktopV1CompatibilityController::class, 'next'])->name('desktop.v1.downloads.next');
        Route::post('downloads/{task}/heartbeat', [LegacyDesktopV1CompatibilityController::class, 'heartbeat'])
            ->whereUuid('task')->name('desktop.v1.downloads.heartbeat');
        Route::post('downloads/{task}/fail', [LegacyDesktopV1CompatibilityController::class, 'fail'])
            ->whereUuid('task')->name('desktop.v1.downloads.fail');
        Route::post('downloads/{task}/multipart/start', [LegacyDesktopV1CompatibilityController::class, 'multipartStart'])
            ->whereUuid('task')->name('desktop.v1.downloads.multipart.start');
        Route::post('downloads/{task}/multipart/complete', [LegacyDesktopV1CompatibilityController::class, 'multipartComplete'])
            ->whereUuid('task')->name('desktop.v1.downloads.multipart.complete');
    });

Route::prefix('api/desktop/v1/centrifugo')
    ->middleware([ObserveDesktopTraffic::class, EnforceJsonDepthMiddleware::class, 'throttle:2400,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::post('rpc', [LegacyDesktopV1CompatibilityController::class, 'rpc'])->name('desktop.v1.centrifugo.rpc');
    });

// Потоковый бинарный upload (до 256 MiB): БЕЗ ValidatePostSize, EnforceJsonDepthMiddleware и web/CSRF.
Route::post('api/desktop/v1/downloads/{task}/upload', [LegacyDesktopV1CompatibilityController::class, 'upload'])
    ->whereUuid('task')
    ->middleware([ObserveDesktopTraffic::class, 'throttle:120,1'])
    ->withoutMiddleware(['web', ValidatePostSize::class, EnforceJsonDepthMiddleware::class])
    ->name('desktop.v1.downloads.upload');

Route::prefix('api/agenthub/v1')
    ->middleware(['throttle:300,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::post('webhook', [AgentHubWebhookController::class, 'handle'])->name('agenthub.v1.webhook');
    });
