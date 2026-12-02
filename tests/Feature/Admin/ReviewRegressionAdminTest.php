<?php

namespace Tests\Feature\Admin;

use App\Enums\ModerationStatus;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\AdminUsers\Pages\EditAdminUser;
use App\Filament\Resources\AdminUsers\Pages\ListAdminUsers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\ProfileReviews\Pages\ListProfileReviews;
use App\Filament\Support\DashboardStats;
use App\Models\Report;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** Admin-side regressions for the review findings. See docs/REVIEW_REPORT.md. */
class ReviewRegressionAdminTest extends AdminTestCase
{
    private function fakeSession(int $adminId): void
    {
        DB::table('sessions')->insert(['id' => 'sess-'.$adminId, 'user_id' => $adminId, 'payload' => 'x', 'last_activity' => time()]);
    }

    public function test_resetting_two_factor_signs_the_admin_out_everywhere(): void
    {
        $target = $this->admin('moderator');
        $this->fakeSession($target->id);
        $this->signIn('super_admin');

        Livewire::test(ListAdminUsers::class)->callAction(TestAction::make('resetTwoFactor')->table($target));

        $this->assertNull($target->fresh()->getAppAuthenticationSecret());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->id)->count());
    }

    public function test_changing_another_admins_password_ends_their_sessions(): void
    {
        $target = $this->admin('moderator');
        $this->fakeSession($target->id);
        $this->signIn('super_admin');

        Livewire::test(EditAdminUser::class, ['record' => $target->id])
            ->fillForm(['password' => 'New-Password-456!', 'password_confirmation' => 'New-Password-456!'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->id)->count());
    }

    public function test_own_password_cannot_be_changed_without_the_current_one(): void
    {
        $self = $this->signIn('super_admin');
        $hash = $self->password;

        Livewire::test(EditAdminUser::class, ['record' => $self->id])
            ->assertFormFieldIsHidden('password')
            ->set('data.password', 'Hijacked-Password-1!')->set('data.password_confirmation', 'Hijacked-Password-1!')
            ->call('save');

        $this->assertSame($hash, $self->fresh()->password);
    }

    public function test_failed_logins_and_logouts_are_audited(): void
    {
        $admin = $this->admin('moderator');

        Livewire::test(Login::class)->fillForm(['email' => $admin->email, 'password' => 'Wrong-Password-123!'])->call('authenticate');
        // The targeted account is the subject; the actor is unknown (not the victim).
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.login_failed', 'admin_user_id' => null, 'subject_type' => 'AdminUser', 'subject_id' => $admin->id]);
        $this->assertStringNotContainsString('Wrong-Password', json_encode(DB::table('audit_logs')->get()));

        $this->actingAs($admin, 'admin');
        auth('admin')->logout();
        $this->assertAudited('admin.logout', $admin->id);
    }

    public function test_viewing_a_report_is_audited(): void
    {
        $member = $this->member();
        $report = Report::factory()->create(['reported_user_id' => $member->id]);
        $admin = $this->signIn('moderator');

        $this->get('/admin/reports/'.$report->id)->assertOk();

        $this->assertAudited('report.view', $admin->id, $report->id);
    }

    public function test_review_queue_puts_hidden_profiles_first_and_ignores_impressions(): void
    {
        $pending = $this->member([], ['moderation_status' => 'pending', 'review_requested_at' => now()->subDays(3)]);
        $resubmitted = $this->member([], ['moderation_status' => 'resubmitted', 'review_requested_at' => now()->subHour()]);
        $held = $this->member([], ['moderation_status' => 'held', 'review_requested_at' => now()]);
        $this->signIn('moderator');

        app(DiscoveryService::class)->recordImpression($pending->profile);

        Livewire::test(ListProfileReviews::class)
            ->assertCanSeeTableRecords([$held->profile, $resubmitted->profile, $pending->profile], inOrder: true);
    }

    /** Revised 2026-12-02 (photos are optional): a photo-less profile can be approved; there is no photo to remove. */
    public function test_a_profile_without_photos_can_be_approved_and_has_no_photo_to_remove(): void
    {
        $member = $this->member([], ['moderation_status' => 'rejected']);
        $member->profile->photos()->delete();
        $member->profile->update(['photos_count' => 0]);
        $this->signIn('moderator');

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->assertActionVisible('approveProfile')
            ->assertActionHidden('removePhoto')
            ->callAction('approveProfile');
        $this->assertSame(ModerationStatus::Approved, $member->profile->fresh()->moderation_status);
    }

    public function test_like_usage_on_the_dashboard_follows_the_reset_timezone(): void
    {
        config(['lovmi.likes.reset_timezone' => 'Pacific/Kiritimati']); // UTC+14: a different calendar day most of the time
        $day = app(DailyLikeAllowance::class)->today();
        DB::table('daily_like_usage')->insert(['identity_hash' => str_repeat('z', 64), 'usage_date' => $day, 'used' => 5, 'quota' => 20, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(1, app(DashboardStats::class)->all()['like_users_today']);
    }
}
