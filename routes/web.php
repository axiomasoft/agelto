<?php

declare(strict_types=1);

use App\Http\Controllers\Documentation\PrivateDocumentationController;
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
    ->middleware([EnforceJsonDepthMiddleware::class, 'throttle:120,1'])
    ->withoutMiddleware(['web'])
    ->group(function (): void {
        Route::get('config', [DesktopWorkstationSyncController::class, 'config'])->name('desktop.v1.config');
        Route::post('ack', [DesktopWorkstationSyncController::class, 'ack'])->name('desktop.v1.ack');
        Route::post('captures', [DesktopWorkstationSyncController::class, 'capture'])->name('desktop.v1.captures');
    });
