<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Settings;
use App\Filament\Resources\AdminUsers\Pages\CreateAdminUser;
use App\Filament\Resources\AdminUsers\Pages\EditAdminUser;
use App\Filament\Resources\AdminUsers\Pages\ListAdminUsers;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Role;
use App\Services\Settings as SettingsService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

class AdminUsersAndSettingsTest extends AdminTestCase
{
    private function roleId(string $name): int
    {
        return Role::query()->where('name', $name)->value('id');
    }

    public function test_super_admin_creates_an_admin_with_a_strong_password(): void
    {
        $admin = $this->signIn('super_admin');
        $form = ['name' => 'New Moderator', 'email' => 'new.mod@example.com', 'role_ids' => [$this->roleId('moderator')], 'is_active' => true];

        Livewire::test(CreateAdminUser::class)
            ->fillForm($form + ['password' => 'short', 'password_confirmation' => 'short'])
            ->call('create')->assertHasFormErrors(['password']);
        Livewire::test(CreateAdminUser::class)
            ->fillForm($form + ['password' => 'Strong-Password-9!', 'password_confirmation' => 'Different-Password-9!'])
            ->call('create')->assertHasFormErrors(['password']);
        $this->assertDatabaseMissing('admin_users', ['email' => 'new.mod@example.com']);

        Livewire::test(CreateAdminUser::class)
            ->fillForm($form + ['password' => 'Strong-Password-9!', 'password_confirmation' => 'Strong-Password-9!'])
            ->call('create')->assertHasNoFormErrors();

        $created = AdminUser::query()->where('email', 'new.mod@example.com')->sole();
        $this->assertTrue(Hash::check('Strong-Password-9!', $created->password));
        $this->assertTrue($created->hasRole('moderator'));
        $this->assertTrue($created->hasPermission('users.ban'));
        $this->assertFalse($created->hasPermission('admins.manage'));
        $this->assertNull($created->getAppAuthenticationSecret());

        $log = AuditLog::query()->where('action', 'admin.create')->sole();
        $this->assertSame([$admin->id, $created->id], [$log->admin_user_id, $log->subject_id]);
        $this->assertStringNotContainsString('Strong-Password-9!', json_encode($log->metadata));
        $this->assertStringNotContainsString($created->password, json_encode($log->metadata));
    }

    public function test_edit_changes_roles_and_never_exposes_secrets(): void
    {
        $admin = $this->signIn('super_admin');
        $target = $this->admin('support');
        $originalHash = $target->password;

        $this->get('/admin/admin-users/'.$target->id.'/edit')->assertOk()
            ->assertDontSee($target->password)->assertDontSee($target->getAppAuthenticationSecret());
        $this->get('/admin/admin-users')->assertOk()->assertDontSee($target->password)->assertDontSee($target->getAppAuthenticationSecret());

        Livewire::test(EditAdminUser::class, ['record' => $target->id])
            ->assertFormSet(['name' => $target->name, 'email' => $target->email, 'password' => null])
            ->fillForm(['name' => 'Renamed', 'role_ids' => [$this->roleId('moderator')], 'is_active' => false])
            ->call('save')->assertHasNoFormErrors();

        $target = $target->fresh();
        $this->assertSame('Renamed', $target->name);
        $this->assertFalse($target->is_active);
        $this->assertTrue($target->hasRole('moderator'));
        $this->assertFalse($target->hasRole('support'));
        $this->assertSame($originalHash, $target->password);

        $log = AuditLog::query()->where('action', 'admin.update')->sole();
        $this->assertSame([$admin->id, $target->id], [$log->admin_user_id, $log->subject_id]);
        $this->assertEqualsCanonicalizing(['name', 'is_active'], $log->metadata['changed']);
        $this->assertFalse($log->metadata['password_changed']);
        $this->assertSame(['moderator'], $log->metadata['roles']);

        Livewire::test(EditAdminUser::class, ['record' => $target->id])
            ->fillForm(['password' => 'Another-Password-7!', 'password_confirmation' => 'Another-Password-7!'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertTrue(Hash::check('Another-Password-7!', $target->fresh()->password));
        $latest = AuditLog::query()->where('action', 'admin.update')->latest('id')->first();
        $this->assertTrue($latest->metadata['password_changed']);
        $this->assertStringNotContainsString('Another-Password-7!', json_encode($latest->metadata));
    }

    public function test_admin_cannot_deactivate_or_demote_themselves(): void
    {
        $admin = $this->signIn('super_admin');

        Livewire::test(EditAdminUser::class, ['record' => $admin->id])
            ->set('data.is_active', false)
            ->set('data.role_ids', [$this->roleId('analyst')])
            ->set('data.name', 'Still Me')
            ->call('save')->assertHasNoFormErrors();

        $admin = $admin->fresh();
        $this->assertSame('Still Me', $admin->name);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertFalse($admin->hasRole('analyst'));

        Livewire::test(ListAdminUsers::class)->assertActionHidden(TestAction::make('resetTwoFactor')->table($admin));
    }

    public function test_reset_two_factor_removes_the_authenticator(): void
    {
        $admin = $this->signIn('super_admin');
        $target = $this->admin('moderator');
        $target->saveAppAuthenticationRecoveryCodes(['hashed-code']);

        Livewire::test(ListAdminUsers::class)
            ->callAction(TestAction::make('resetTwoFactor')->table($target))->assertHasNoActionErrors();

        $target = $target->fresh();
        $this->assertNull($target->getAppAuthenticationSecret());
        $this->assertNull($target->getAppAuthenticationRecoveryCodes());
        $this->assertAudited('admin.reset_2fa', $admin->id, $target->id);

        // Two-factor is optional: after a reset the administrator signs in with the password only.
        $this->actingAs($target, 'admin');
        $this->get('/admin')->assertOk();
    }

    public function test_moderator_cannot_manage_admins_or_settings(): void
    {
        $target = $this->admin('support');
        $this->signIn('moderator');

        $this->get('/admin/admin-users/'.$target->id.'/edit')->assertForbidden();
        Livewire::test(CreateAdminUser::class)->assertForbidden();
        Livewire::test(EditAdminUser::class, ['record' => $target->id])->assertForbidden();
        Livewire::test(Settings::class)->assertForbidden();
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['admin.update', 'admin.create', 'settings.update'])->count());
    }

    public function test_settings_are_validated_saved_and_audited(): void
    {
        $admin = $this->signIn('super_admin');

        $this->get('/admin/settings')->assertOk()
            ->assertSee('Daily like limit')->assertSee('All monetisation features are off')->assertSee('Payments: off')
            ->assertDontSee(config('telegram.bot_token'))->assertDontSee(config('telegram.webhook_secret'));

        Livewire::test(Settings::class)
            ->assertFormSet(['likes__daily_limit' => 20])
            ->fillForm(['likes__daily_limit' => 0])->call('save')->assertHasFormErrors(['likes__daily_limit'])
            ->fillForm(['likes__daily_limit' => 21])->call('save')->assertHasFormErrors(['likes__daily_limit'])
            ->fillForm(['likes__daily_limit' => 'abc'])->call('save')->assertHasFormErrors(['likes__daily_limit']);
        $this->assertDatabaseCount('app_settings', 0);

        Livewire::test(Settings::class)
            ->fillForm(['likes__daily_limit' => 15, 'moderation__auto_hide_reports' => 3])
            ->call('save')->assertHasNoFormErrors();

        $settings = app(SettingsService::class);
        $this->assertSame(15, $settings->dailyLikeLimit());
        $this->assertSame(3, $settings->int('moderation.auto_hide_reports'));
        $this->assertDatabaseHas('app_settings', ['key' => 'likes.daily_limit', 'updated_by_id' => $admin->id]);
        $this->assertDatabaseMissing('app_settings', ['key' => 'discovery.skip_cooldown_days']);

        $log = AuditLog::query()->where('action', 'settings.update')->sole();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertEquals(['from' => 20, 'to' => 15], $log->metadata['changes']['likes.daily_limit']);
        $this->assertArrayNotHasKey('discovery.skip_cooldown_days', $log->metadata['changes']);
        // Lovmi has no internal chat any more, so there is no chat setting to edit.
        $this->assertArrayNotHasKey('chat.retention_days', SettingsService::EDITABLE);
    }
}
