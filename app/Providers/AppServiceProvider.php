<?php

namespace App\Providers;

use App\Logging\RedactingLogManager;
use App\Services\Metrics;
use App\Services\Settings;
use App\Telegram\TelegramClient;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Settings::class);
        $this->app->singleton(Metrics::class);
        $this->app->singleton(TelegramClient::class);
        // Redaction also on Laravel's emergency logger (see RedactingLogManager).
        $this->app->singleton('log', fn ($app) => new RedactingLogManager($app));
    }

    public function boot(): void
    {
        // Strong administrator passwords everywhere Password::defaults() is used.
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());

        // Behind Nginx / a TLS proxy: real client IP (login throttling, audit log) and HTTPS detection.
        if (filled($proxies = config('app.trusted_proxies'))) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies)));
        }
    }
}
