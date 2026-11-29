<?php

namespace Tests\Feature\Admin;

use App\Enums\UserStatus;
use App\Filament\Support\DashboardStats;
use App\Filament\Widgets\ActivityChart;
use App\Filament\Widgets\AudienceStats;
use App\Filament\Widgets\EngagementStats;
use App\Filament\Widgets\SafetyStats;
use App\Models\AdminUser;
use App\Models\Block;
use App\Models\DailyLikeUsage;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Referral;
use App\Models\Report;
use App\Models\User;
use Livewire\Livewire;

class DashboardTest extends AdminTestCase
{
    public function test_stats_come_from_the_database(): void
    {
        $a = $this->member();
        $b = $this->member(['last_active_at' => now()->subDays(3)]);
        $c = $this->member(['last_active_at' => now()->subDays(20), 'status' => UserStatus::Suspended, 'suspended_until' => now()->addDay()]);
        $banned = $this->member(['status' => UserStatus::Banned, 'last_active_at' => now()->subDays(40)]);
        User::factory()->create(['created_at' => now()->subDays(10), 'last_active_at' => now()->subDays(10)]); // still registering
        User::factory()->create(['status' => UserStatus::Deleted]);

        Like::query()->create(['liker_id' => $a->id, 'liked_id' => $b->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);
        Like::query()->create(['liker_id' => $b->id, 'liked_id' => $a->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);
        Like::query()->create(['liker_id' => $a->id, 'liked_id' => $c->id, 'usage_date' => now()->subDays(2)->toDateString(), 'created_at' => now()->subDays(2)]);
        Like::query()->create(['liker_id' => $c->id, 'liked_id' => $b->id, 'usage_date' => now()->subDays(2)->toDateString(), 'created_at' => now()->subDays(2)]);
        DatingMatch::query()->create(['public_id' => 'match0000001', 'user_low_id' => min($a->id, $b->id), 'user_high_id' => max($a->id, $b->id)]);
        Block::query()->create(['blocker_id' => $a->id, 'blocked_id' => $banned->id, 'created_at' => now()]);
        Report::factory()->create(['reported_user_id' => $banned->id, 'reporter_id' => $a->id]);
        Report::factory()->create(['reported_user_id' => $banned->id, 'reporter_id' => $b->id, 'status' => 'in_review']);
        Report::factory()->create(['reported_user_id' => $c->id, 'reporter_id' => $b->id, 'status' => 'resolved']);
        Referral::query()->create(['referrer_id' => $a->id, 'referred_user_id' => $b->id, 'link_used_at' => now(), 'profile_completed_at' => now()]);
        Referral::query()->create(['referrer_id' => $a->id, 'referred_user_id' => $c->id, 'link_used_at' => now()]);
        $today = now('UTC')->toDateString();
        DailyLikeUsage::query()->create(['identity_hash' => str_repeat('a', 64), 'usage_date' => $today, 'used' => 20, 'quota' => 20]);
        DailyLikeUsage::query()->create(['identity_hash' => str_repeat('b', 64), 'usage_date' => $today, 'used' => 10, 'quota' => 20]);
        DailyLikeUsage::query()->create(['identity_hash' => str_repeat('c', 64), 'usage_date' => $today, 'used' => 0, 'quota' => 20]);
        DailyLikeUsage::query()->create(['identity_hash' => str_repeat('a', 64), 'usage_date' => now('UTC')->subDay()->toDateString(), 'used' => 20, 'quota' => 20]);

        $stats = app(DashboardStats::class)->all();

        $this->assertSame(5, $stats['users_total']);
        $this->assertSame(4, $stats['users_registered']);
        $this->assertSame(80.0, $stats['registration_rate']);
        $this->assertSame(4, $stats['profiles_completed']);
        $this->assertSame(2, $stats['profiles_active']);
        $this->assertSame(1, $stats['dau']);
        $this->assertSame(2, $stats['wau']);
        // Activity counts registered members only (active or hidden), not suspended/banned/unfinished accounts.
        $this->assertSame(2, $stats['mau']);
        $this->assertSame(4, $stats['new_today']);
        $this->assertSame(4, $stats['new_week']);
        $this->assertSame(2, $stats['likes_today']);
        $this->assertSame(4, $stats['likes_total']);
        $this->assertSame(1, $stats['matches_today']);
        $this->assertSame(1, $stats['matches_total']);
        $this->assertSame(25.0, $stats['match_rate']);
        $this->assertSame(2, $stats['reports_open']);
        $this->assertSame(1, $stats['blocks_total']);
        $this->assertSame(1, $stats['users_suspended']);
        $this->assertSame(1, $stats['users_banned']);
        $this->assertSame(2, $stats['referrals_total']);
        $this->assertSame(1, $stats['referrals_converted']);
        $this->assertSame(50.0, $stats['referral_rate']);
        $this->assertSame(20, $stats['like_limit']);
        $this->assertSame(2, $stats['like_users_today']);
        $this->assertSame(15.0, $stats['like_average_today']);
        $this->assertSame(1, $stats['like_exhausted_today']);

        $series = app(DashboardStats::class)->series(14);
        $this->assertCount(14, $series['labels']);
        $this->assertSame(2, end($series['likes']));
        $this->assertSame(4, array_sum($series['likes']));
        $this->assertSame(6, array_sum($series['registrations'])); // every account row created in the window
        $this->assertSame(5, end($series['registrations']));

        $this->signIn('analyst');
        $this->get('/admin')->assertOk();
        Livewire::test(AudienceStats::class)->assertSee('Registered users')->assertSee('DAU / WAU / MAU')->assertSee('1 / 2 / 2');
        Livewire::test(EngagementStats::class)->assertSee('Daily like limit')->assertSee('Referral conversions')->assertSee('25.0%');
        Livewire::test(SafetyStats::class)->assertSee('Open reports')->assertSee('Banned accounts');
        Livewire::test(ActivityChart::class)->assertOk();
    }

    public function test_widgets_are_hidden_without_the_dashboard_permission(): void
    {
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin, 'admin');

        foreach ([AudienceStats::class, EngagementStats::class, SafetyStats::class, ActivityChart::class] as $widget) {
            $this->assertFalse($widget::canView());
        }
        Livewire::test(AudienceStats::class)->assertDontSee('Registered users');
    }
}
