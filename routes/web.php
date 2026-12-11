<?php

declare(strict_types=1);

use App\Http\Controllers\Documentation\PrivateDocumentationController;
use ControLlm\Laravel\Http\Controllers\AgentHubWebhookController;
use App\Http\Controllers\Procurement\DesktopControlProxyController;
use App\Http\Controllers\Procurement\DesktopDownloadController;
use App\Http\Controllers\Procurement\DesktopWorkstationSyncController;
use App\Http\Middleware\EnforceJsonDepthMiddleware;
use Illuminate\Auth\Middleware\Authenticate;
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
    ->middleware([EnforceJsonDepthMiddleware::class, 'throttle:240,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::get('config', [DesktopWorkstationSyncController::class, 'config'])->name('desktop.v1.config');
        Route::post('ack', [DesktopWorkstationSyncController::class, 'ack'])->name('desktop.v1.ack');
        Route::post('captures', [DesktopWorkstationSyncController::class, 'capture'])->name('desktop.v1.captures');
        Route::post('downloads/next', [DesktopDownloadController::class, 'next'])->name('desktop.v1.downloads.next');
        Route::post('downloads/{task}/heartbeat', [DesktopDownloadController::class, 'heartbeat'])
            ->whereUuid('task')->name('desktop.v1.downloads.heartbeat');
        Route::post('downloads/{task}/fail', [DesktopDownloadController::class, 'fail'])
            ->whereUuid('task')->name('desktop.v1.downloads.fail');
        Route::post('downloads/{task}/multipart/start', [DesktopDownloadController::class, 'multipartStart'])
            ->whereUuid('task')->name('desktop.v1.downloads.multipart.start');
        Route::post('downloads/{task}/multipart/complete', [DesktopDownloadController::class, 'multipartComplete'])
            ->whereUuid('task')->name('desktop.v1.downloads.multipart.complete');
    });

Route::prefix('api/desktop/v1/centrifugo')
    ->middleware([EnforceJsonDepthMiddleware::class, 'throttle:2400,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::post('connect', [DesktopControlProxyController::class, 'connect'])->name('desktop.v1.centrifugo.connect');
        Route::post('rpc', [DesktopControlProxyController::class, 'rpc'])->name('desktop.v1.centrifugo.rpc');
    });

// Потоковый бинарный upload (до 256 MiB): БЕЗ EnforceJsonDepthMiddleware и БЕЗ web/CSRF.
Route::post('api/desktop/v1/downloads/{task}/upload', [DesktopDownloadController::class, 'upload'])
    ->whereUuid('task')
    ->middleware(['throttle:120,1'])
    ->withoutMiddleware(['web'])
    ->name('desktop.v1.downloads.upload');

Route::prefix('api/agenthub/v1')
    ->middleware(['throttle:300,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::post('webhook', [AgentHubWebhookController::class, 'handle'])->name('agenthub.v1.webhook');
    });
