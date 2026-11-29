<?php

use App\Http\Controllers\Admin\ExportController;
use App\Http\Controllers\Admin\PhotoController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\VerifyTelegramSecret;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::redirect('/', '/admin');

// No session: monitoring probes must not create session rows.
Route::get('/health', HealthController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class,
        EncryptCookies::class, AddQueuedCookiesToResponse::class,
        PreventRequestForgery::class])
    ->middleware('throttle:60,1');

// Stateless: no session, no cookies, no CSRF token — authenticated by the secret header instead.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        PreventRequestForgery::class,
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
    ])
    // No IP throttle: all traffic comes from Telegram's few addresses. Floods are limited per member
    // in UpdateProcessor, and unauthenticated requests are rejected before any work is done.
    ->middleware([VerifyTelegramSecret::class])
    ->name('telegram.webhook');

// Admin photo proxy. Same session/CSRF stack as the panel ("web"), plus the panel's authentication
// (guard "admin", active admins only) and the mandatory two-factor check. Permissions are checked in the controller.
Route::get('/admin/photos/{photo}', PhotoController::class)
    ->whereNumber('photo')
    ->middleware([
        Authenticate::class,
        EnsureMultiFactorAuthenticationIsEnabled::class,
        // A review page shows up to 50 profiles with several photos each; file paths are cached.
        'throttle:600,1',
    ])
    ->name('admin.photos.show');

// Admin export downloads: same protection as the photo proxy, plus a signed, short-lived URL. The
// controller re-checks the permission and serves only files created by the signed-in administrator.
Route::get('/admin/exports/{file}', ExportController::class)
    ->where('file', '[a-f0-9-]{36}')
    ->middleware([
        Authenticate::class,
        EnsureMultiFactorAuthenticationIsEnabled::class,
        'signed',
        'throttle:30,1',
    ])
    ->name('admin.exports.download');
