<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\VerifyTelegramSecret;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// No session: monitoring probes must not create session rows.
Route::get('/health', HealthController::class)
    ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Cookie\Middleware\EncryptCookies::class, \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])
    ->middleware('throttle:60,1');

// Stateless: no session, no cookies, no CSRF token — authenticated by the secret header instead.
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    ])
    // No IP throttle: all traffic comes from Telegram's few addresses. Floods are limited per member
    // in UpdateProcessor, and unauthenticated requests are rejected before any work is done.
    ->middleware([VerifyTelegramSecret::class])
    ->name('telegram.webhook');

// Admin photo proxy. Same session/CSRF stack as the panel ("web"), plus the panel's authentication
// (guard "admin", active admins only) and the mandatory two-factor check. Permissions are checked in the controller.
Route::get('/admin/photos/{photo}', \App\Http\Controllers\Admin\PhotoController::class)
    ->whereNumber('photo')
    ->middleware([
        \Filament\Http\Middleware\Authenticate::class,
        \Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled::class,
        'throttle:240,1',
    ])
    ->name('admin.photos.show');
