<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Auth\Login;
use App\Models\AuditLog;
use Filament\Facades\Filament;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

class AuthenticationTest extends AdminTestCase
{
    private const PASSWORD = 'Test-Password-123!';

    public function test_login_page_loads_without_registration_reset_or_remember_me(): void
    {
        $this->get('/admin/login')->assertOk()->assertSee('Lovmi Admin')
            ->assertDontSee('Remember me')->assertDontSee('Forgot password')->assertDontSee('Sign up');

        $panel = Filament::getPanel('admin');
        $this->assertFalse($panel->hasRegistration());
        $this->assertFalse($panel->hasPasswordReset());
        $this->assertTrue($panel->hasProfile());
        $this->assertSame('admin', $panel->getAuthGuard());
        // Two-factor is available but optional.
        $this->assertTrue($panel->hasMultiFactorAuthentication());
        $this->assertFalse($panel->isMultiFactorAuthenticationRequired());
        $this->get('/admin/register')->assertNotFound();
        $this->get('/admin/password-reset/request')->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/members')->assertRedirect('/admin/login');
        $this->get('/admin/settings')->assertRedirect('/admin/login');
    }

    public function test_wrong_password_is_rejected(): void
    {
        $admin = $this->admin('moderator');

        Livewire::test(Login::class)
            ->fillForm(['email' => $admin->email, 'password' => 'Wrong-Password-123!'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        $this->assertGuest('admin');
        $this->assertNull($admin->fresh()->last_login_at);
    }

    public function test_login_is_rate_limited(): void
    {
        $admin = $this->admin('moderator', twoFactor: false);
        $login = Livewire::test(Login::class);

        for ($i = 0; $i < 5; $i++) {
            $login->fillForm(['email' => $admin->email, 'password' => 'Wrong-Password-123!'])->call('authenticate');
        }

        // The sixth attempt is throttled even though the password is now correct.
        $login->fillForm(['email' => $admin->email, 'password' => self::PASSWORD])->call('authenticate')->assertNotified();
        $this->assertGuest('admin');
    }

    public function test_admin_without_two_factor_signs_in_with_email_and_password_only(): void
    {
        $admin = $this->admin('super_admin', twoFactor: false);

        Livewire::test(Login::class)
            ->fillForm(['email' => $admin->email, 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        // Two-factor is optional: no code and no forced set-up.
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertNotNull($admin->fresh()->last_login_at);
        $this->assertAudited('admin.login', $admin->id, $admin->id);
        foreach (['/admin', '/admin/members', '/admin/reports', '/admin/settings', '/admin/admin-users', '/admin/audit-log'] as $url) {
            $this->get($url)->assertOk();
        }

        // Logout ends the session.
        $this->post(Filament::getPanel('admin')->getLogoutUrl())->assertRedirect();
        $this->assertGuest('admin');
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->assertAudited('admin.logout', $admin->id);
    }

    public function test_two_factor_can_still_be_enabled_from_the_profile(): void
    {
        $this->actingAs($this->admin('moderator', twoFactor: false), 'admin');
        $this->get('/admin/profile')->assertOk()->assertSee('Authenticator app');
    }

    public function test_existing_enrolments_are_cleared_so_every_admin_signs_in_without_a_code(): void
    {
        $enrolled = $this->admin('super_admin');
        $enrolled->saveAppAuthenticationRecoveryCodes(['hashed-code']);
        $plain = $this->admin('moderator', twoFactor: false);
        $passwordHash = $enrolled->getAuthPassword();

        (require database_path('migrations/2026_11_29_000010_clear_existing_admin_two_factor.php'))->up();

        $enrolled = $enrolled->fresh();
        $this->assertNull($enrolled->getAppAuthenticationSecret());
        $this->assertNull($enrolled->getAppAuthenticationRecoveryCodes());
        // Account, password, role and permissions are preserved.
        $this->assertSame($passwordHash, $enrolled->getAuthPassword());
        $this->assertTrue($enrolled->is_active);
        $this->assertTrue($enrolled->hasRole('super_admin'));
        $this->assertTrue($enrolled->hasPermission('users.view'));
        $this->assertAudited('admin.reset_2fa', null, $enrolled->id);
        $this->assertSame(0, AuditLog::query()->where('action', 'admin.reset_2fa')->where('subject_id', $plain->id)->count());

        // Email and password alone sign in: no verification code is requested.
        Livewire::test(Login::class)
            ->fillForm(['email' => $enrolled->email, 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertDontSee('Authenticator app');
        $this->assertAuthenticatedAs($enrolled, 'admin');
        $this->get('/admin')->assertOk();
    }

    /** Two-factor remains an opt-in feature: an administrator who enables it again is challenged. */
    public function test_admin_with_two_factor_must_pass_the_challenge(): void
    {
        $admin = $this->admin('moderator');

        $login = Livewire::test(Login::class)
            ->fillForm(['email' => $admin->email, 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        // The password alone is not enough.
        $this->assertGuest('admin');
        $this->assertNull($admin->fresh()->last_login_at);
        $this->get('/admin')->assertRedirect('/admin/login');

        $login->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors(['data.multiFactor.app.code']);
        $this->assertGuest('admin');

        $code = (new Google2FA)->getCurrentOtp($admin->getAppAuthenticationSecret());
        $login->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasNoErrors();

        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertNotNull($admin->fresh()->last_login_at);
        $this->assertAudited('admin.login', $admin->id, $admin->id);
        $this->assertSame(1, AuditLog::query()->where('action', 'admin.login')->count());
        $this->get('/admin')->assertOk();
    }

    public function test_inactive_admin_cannot_sign_in_or_use_an_existing_session(): void
    {
        $admin = $this->admin('super_admin', attributes: ['is_active' => false]);

        Livewire::test(Login::class)
            ->fillForm(['email' => $admin->email, 'password' => self::PASSWORD])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);
        $this->assertGuest('admin');

        $this->actingAs($admin, 'admin');
        $this->get('/admin')->assertForbidden();
        $this->get('/admin/members')->assertForbidden();
        $this->assertFalse($admin->hasPermission('users.view'));
    }

    public function test_panel_requests_are_csrf_protected_and_session_is_hardened(): void
    {
        $middleware = Filament::getPanel('admin')->getMiddleware();
        $this->assertContains(PreventRequestForgery::class, $middleware);
        $this->assertContains(AuthenticateSession::class, $middleware);

        $config = require config_path('session.php');
        $this->assertTrue($config['expire_on_close']);
        $this->assertLessThanOrEqual(30, $config['lifetime']);
        $this->assertTrue($config['http_only']);
        $this->assertContains($config['same_site'], ['lax', 'strict']);
    }

    public function test_console_reset_removes_a_lost_authenticator(): void
    {
        $admin = $this->admin('super_admin');
        $this->artisan('lovmi:admin:reset-2fa', ['email' => $admin->email, '--force' => true])->assertSuccessful();

        $this->assertNull($admin->fresh()->getAppAuthenticationSecret());
        $this->assertAudited('admin.reset_2fa');
        Livewire::test(Login::class)->fillForm(['email' => $admin->email, 'password' => self::PASSWORD])->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($admin, 'admin');
    }
}
