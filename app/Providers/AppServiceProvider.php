<?php

namespace App\Providers;

use App\Telegram\Router;
use App\Telegram\UpdateProcessor;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Services\Settings::class);
        $this->app->singleton(\App\Services\Metrics::class);
        $this->app->singleton(\App\Telegram\TelegramClient::class);
    }

    public function boot(): void
    {
        // Strong administrator passwords everywhere Password::defaults() is used.
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());

        // Behind Nginx / a TLS proxy: real client IP (login throttling, audit log) and HTTPS detection.
        if (filled($proxies = config('app.trusted_proxies'))) {
            \Illuminate\Http\Middleware\TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies)));
        }
    }
}
