<?php

namespace Tests\Feature\Admin;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

abstract class AdminTestCase extends TestCase
{
    use RefreshDatabase;

    /** Tests that need their own Bot API responses set this to false and call fakeTelegram() themselves (first fake wins). */
    protected bool $fakeTelegramOnSetUp = true;

    protected function setUp(): void
    {
        parent::setUp();

        // Notifications are sent synchronously in tests; none may reach the real Bot API.
        if ($this->fakeTelegramOnSetUp) {
            $this->fakeTelegram();
        }
    }

    /** An administrator with the given role. With $twoFactor the account is already enrolled in app authentication. */
    protected function admin(string $role = 'moderator', bool $twoFactor = true, array $attributes = []): AdminUser
    {
        $admin = AdminUser::factory()->role($role)->create($attributes);

        if ($twoFactor) {
            $admin->saveAppAuthenticationSecret((new Google2FA)->generateSecretKey(16));
        }

        return $admin;
    }

    protected function signIn(string $role = 'moderator'): AdminUser
    {
        $admin = $this->admin($role);
        $this->actingAs($admin, 'admin');

        return $admin;
    }

    protected function member(array $attributes = [], array $profile = [], int $photos = 1): User
    {
        return User::factory()->member($profile, [], $photos)->create($attributes);
    }

    protected function assertAudited(string $action, ?int $adminId = null, ?int $subjectId = null): void
    {
        $this->assertTrue(
            AuditLog::query()->where('action', $action)
                ->when($adminId, fn ($query) => $query->where('admin_user_id', $adminId))
                ->when($subjectId, fn ($query) => $query->where('subject_id', $subjectId))
                ->exists(),
            "Expected an audit log entry [{$action}].",
        );
    }
}
