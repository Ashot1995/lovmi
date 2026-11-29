<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Models\AdminUser;
use App\Models\Appeal;
use App\Models\AuditLog;
use App\Models\ModerationAction;
use App\Models\Profile;
use App\Models\Report;
use App\Models\User;
use App\Policies\AdminUserPolicy;
use App\Policies\AppealPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\ModerationActionPolicy;
use App\Policies\ProfilePolicy;
use App\Policies\ReportPolicy;
use App\Policies\UserPolicy;
use App\Services\AuditLogger;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Auth\Events\Login as LoginEvent;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Middleware\ShareErrorsFromSession;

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
            ->navigationGroups(['Moderation', 'Records', 'Administration'])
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

        Event::listen(\Illuminate\Auth\Events\Failed::class, function (\Illuminate\Auth\Events\Failed $event): void {
            if ($event->guard === 'admin') {
                // The typed email only (never the password); the account id when it exists.
                app(AuditLogger::class)->log('admin.login_failed', $event->user instanceof AdminUser ? $event->user : null,
                    ['email' => mb_substr((string) ($event->credentials['email'] ?? ''), 0, 255)], null);
            }
        });
        Event::listen(\Illuminate\Auth\Events\Logout::class, function (\Illuminate\Auth\Events\Logout $event): void {
            if ($event->guard === 'admin' && $event->user instanceof AdminUser) {
                app(AuditLogger::class)->log('admin.logout', $event->user, [], $event->user->id);
            }
        });
        // Livewire update requests re-run this middleware too, so a removed authenticator takes effect
        // on an already-open page, not only on the next full page load.
        \Livewire\Livewire::addPersistentMiddleware([\Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled::class]);

        Event::listen(LoginEvent::class, function (LoginEvent $event): void {
            if ($event->guard !== 'admin' || ! $event->user instanceof AdminUser) {
                return;
            }

            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            app(AuditLogger::class)->log('admin.login', $event->user, [], $event->user->id);
        });
    }
}
