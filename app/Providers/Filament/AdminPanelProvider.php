<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Models\AdCampaign;
use App\Models\AdminUser;
use App\Models\Appeal;
use App\Models\AuditLog;
use App\Models\FinancialAuditLog;
use App\Models\ModerationAction;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Report;
use App\Models\Subscription;
use App\Models\User;
use App\Policies\AdCampaignPolicy;
use App\Policies\AdminUserPolicy;
use App\Policies\AppealPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\FinancialAuditLogPolicy;
use App\Policies\ModerationActionPolicy;
use App\Policies\PaymentEventPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\ProductPolicy;
use App\Policies\ProfilePolicy;
use App\Policies\ReportPolicy;
use App\Policies\SubscriptionPolicy;
use App\Policies\UserPolicy;
use App\Services\AuditLogger;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login as LoginEvent;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Lovmi Admin')
            ->authGuard('admin')
            // No registration and no public password reset: accounts come from the CLI or an administrator.
            ->login(Login::class)
            ->profile()
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
            ], isRequired: true)
            // A resource without a complete policy is a programming error, never an open door.
            ->strictAuthorization()
            ->globalSearch(false)
            ->colors([
                'primary' => Color::Rose,
            ])
            ->navigationGroups(['Moderation', 'Monetization', 'Records', 'Administration'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                // CSRF protection for every panel request.
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Report::class, ReportPolicy::class);
        Gate::policy(Profile::class, ProfilePolicy::class);
        Gate::policy(Appeal::class, AppealPolicy::class);
        Gate::policy(ModerationAction::class, ModerationActionPolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(AdminUser::class, AdminUserPolicy::class);
        // Monetization: read-only financial records and configuration; nothing is ever deletable.
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Subscription::class, SubscriptionPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(PaymentEvent::class, PaymentEventPolicy::class);
        Gate::policy(AdCampaign::class, AdCampaignPolicy::class);
        Gate::policy(FinancialAuditLog::class, FinancialAuditLogPolicy::class);

        Event::listen(Failed::class, function (Failed $event): void {
            if ($event->guard === 'admin') {
                // Unauthenticated traffic must not grow the audit log without bound: at most 30 rows per
                // minute in total. The typed value is stored only when it is an existing administrator's
                // email (a password typed into the email field is never stored), otherwise only a hash.
                if (! RateLimiter::attempt('admin-login-failed-audit', 30, fn () => true, 60)) {
                    return;
                }
                $typed = mb_substr((string) ($event->credentials['email'] ?? ''), 0, 255);
                $known = $event->user instanceof AdminUser;
                app(AuditLogger::class)->log('admin.login_failed', $known ? $event->user : null,
                    $known ? ['email' => $typed] : ['typed_hash' => substr(hash_hmac('sha256', $typed, (string) config('app.key')), 0, 16)], null);
            }
        });
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->guard === 'admin' && $event->user instanceof AdminUser) {
                app(AuditLogger::class)->log('admin.logout', $event->user, [], $event->user->id);
            }
        });
        // Livewire update requests re-run this middleware too, so a removed authenticator takes effect
        // on an already-open page, not only on the next full page load.
        Livewire::addPersistentMiddleware([EnsureMultiFactorAuthenticationIsEnabled::class]);

        Event::listen(LoginEvent::class, function (LoginEvent $event): void {
            if ($event->guard !== 'admin' || ! $event->user instanceof AdminUser) {
                return;
            }

            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            app(AuditLogger::class)->log('admin.login', $event->user, [], $event->user->id);
        });
    }
}
