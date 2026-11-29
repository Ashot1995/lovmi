<?php

namespace Tests\Feature\Admin;

use App\Enums\UserStatus;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\ModerationActions\ModerationActionResource;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Widgets\AudienceStats;
use App\Filament\Widgets\EngagementStats;
use App\Filament\Widgets\SafetyStats;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\ModerationAction;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class PermissionsTest extends AdminTestCase
{
    private const PAGES = [
        'dashboard' => '/admin',
        'members' => '/admin/members',
        'reports' => '/admin/reports',
        'profile-review' => '/admin/profile-review',
        'appeals' => '/admin/appeals',
        'moderation-history' => '/admin/moderation-history',
        'audit-log' => '/admin/audit-log',
        'admin-users' => '/admin/admin-users',
        'admin-users.create' => '/admin/admin-users/create',
        'settings' => '/admin/settings',
    ];

    public static function matrix(): array
    {
        return [
            'super_admin' => ['super_admin', array_keys(self::PAGES)],
            'moderator' => ['moderator', ['dashboard', 'members', 'reports', 'profile-review', 'appeals', 'moderation-history']],
            'support' => ['support', ['dashboard', 'members', 'reports', 'moderation-history']],
            'analyst' => ['analyst', ['dashboard']],
        ];
    }

    #[DataProvider('matrix')]
    public function test_each_role_reaches_only_its_pages(string $role, array $allowed): void
    {
        $this->signIn($role);

        foreach (self::PAGES as $name => $url) {
            $response = $this->get($url);
            in_array($name, $allowed, true)
                ? $response->assertOk()
                : $response->assertForbidden();
        }
    }

    public function test_analyst_sees_the_dashboard_and_no_personal_data(): void
    {
        $member = $this->member(['telegram_username' => 'very_private_handle'], ['display_name' => 'Zarmanazan', 'bio' => 'A very private bio']);
        $report = Report::factory()->create(['reported_user_id' => $member->id, 'description' => 'Secret report text']);
        $this->signIn('analyst');

        $this->get('/admin')->assertOk()
            ->assertDontSee('Zarmanazan')->assertDontSee('very_private_handle')->assertDontSee((string) $member->telegram_id)
            ->assertDontSee('Members')->assertDontSee('Audit log');

        foreach ([AudienceStats::class, EngagementStats::class, SafetyStats::class] as $widget) {
            Livewire::test($widget)->assertDontSee('Zarmanazan')->assertDontSee('very_private_handle')->assertDontSee((string) $member->telegram_id);
        }

        $this->get('/admin/members/'.$member->id)->assertForbidden();
        $this->get('/admin/reports/'.$report->id)->assertForbidden();
        $this->get('/admin/photos/'.$member->profile->photos->first()->id)->assertForbidden();
        $this->assertSame(0, AuditLog::query()->where('action', 'member.view')->count());
    }

    public function test_admin_without_any_role_gets_nothing(): void
    {
        $admin = AdminUser::factory()->create();
        $admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $this->actingAs($admin, 'admin');

        foreach (self::PAGES as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_support_cannot_ban_suspend_or_warn(): void
    {
        $member = $this->member();
        $this->signIn('support');

        $page = Livewire::test(ViewMember::class, ['record' => $member->id])
            ->assertActionVisible('note')
            ->assertActionHidden('ban')
            ->assertActionHidden('suspend')
            ->assertActionHidden('warn')
            ->assertActionHidden('rejectProfile');

        // Calling the hidden action directly must not do anything either.
        try {
            $page->callAction('ban', data: ['reason' => 'Trying to bypass the UI']);
        } catch (\Throwable) {
            // Refusing loudly is fine too.
        }

        $this->assertSame(UserStatus::Active, $member->fresh()->status);
        $this->assertSame(0, ModerationAction::query()->count());
        $this->assertDatabaseCount('banned_identities', 0);
    }

    public function test_nothing_is_deletable_or_editable_in_permanent_records(): void
    {
        $admin = $this->signIn('super_admin');
        $member = $this->member();
        $report = Report::factory()->create(['reported_user_id' => $member->id]);
        $action = ModerationAction::query()->create(['user_id' => $member->id, 'action' => 'note', 'reason' => 'x', 'created_at' => now()]);
        $log = AuditLog::query()->create(['action' => 'test', 'metadata' => [], 'created_at' => now()]);

        foreach ([[MemberResource::class, $member], [ReportResource::class, $report], [ModerationActionResource::class, $action], [AuditLogResource::class, $log]] as [$resource, $record]) {
            $this->assertFalse($resource::canCreate(), $resource);
            $this->assertFalse($resource::canEdit($record), $resource);
            $this->assertFalse($resource::canDelete($record), $resource);
            $this->assertFalse($resource::canDeleteAny(), $resource);
            $this->assertFalse($resource::canForceDelete($record), $resource);
            $this->assertArrayNotHasKey('create', $resource::getPages());
            $this->assertArrayNotHasKey('edit', $resource::getPages());

            foreach (['update', 'delete', 'forceDelete', 'restore', 'replicate'] as $ability) {
                $this->assertFalse(Gate::forUser($admin)->allows($ability, $record), $resource.' '.$ability);
            }
        }

        $this->assertTrue(User::query()->whereKey($member->id)->exists());
    }
}
