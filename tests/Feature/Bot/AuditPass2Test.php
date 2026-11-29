<?php

namespace Tests\Feature\Bot;

use App\Enums\ModerationStatus;
use App\Enums\ReportCategory;
use App\Models\Like;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Membership;
use App\Monetization\SubscriptionService;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\ReportService;

/** Regression tests for the full-project audit, pass 2. */
class AuditPass2Test extends MonetizationTestCase
{
    public function test_renewal_changes_never_revive_a_refunded_subscription(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $this->pay($member, $this->order($member, 'premium_monthly'));
        $subscription = Subscription::query()->sole();
        $stale = $subscription->replicate()->setRawAttributes($subscription->getAttributes(), true);

        // A refund ends it; a Resume or a Telegram "subscription" update built on the old state follows.
        Subscription::query()->whereKey($subscription->id)->update(['status' => 'refunded', 'auto_renew' => false, 'current_period_end' => now()]);
        $this->assertFalse(app(SubscriptionService::class)->markRenewal($stale, true, 'member'));
        $this->assertSame('none', app(SubscriptionService::class)->setAutoRenew($member->fresh(), true));

        $this->assertSame('refunded', $subscription->fresh()->status);
        $this->assertFalse(app(Membership::class)->isPremium($member->fresh()));
    }

    public function test_expiry_skips_a_subscription_renewed_after_it_was_selected(): void
    {
        $member = User::factory()->member()->create();
        $subscription = $this->premium($member, 30);
        // Simulates the state expireDue would see after a concurrent extension: not due any more.
        $subscription->update(['current_period_end' => now()->addDays(10)]);

        $this->assertSame(0, app(SubscriptionService::class)->expireDue());
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_a_reported_liker_is_not_offered_or_announced(): void
    {
        $member = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        $liker = User::factory()->member([], ['interested_in' => 'men'])->create();
        app(ReportService::class)->create($member, $liker, ReportCategory::Harassment, null, 'discovery');
        app(LikeService::class)->like($liker, $member);

        $this->assertSame(0, app(DiscoveryService::class)->receivedLikes($member)->count());
        $this->assertNotSent('liked you', $member);
    }

    public function test_hidden_member_under_review_cannot_browse_likes(): void
    {
        $member = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['status' => 'hidden']);
        $member->profile->update(['moderation_status' => ModerationStatus::Rejected]);
        $liker = User::factory()->member([], ['interested_in' => 'men'])->create();
        Like::query()->create(['liker_id' => $liker->id, 'liked_id' => $member->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);

        $this->sendText($member, '/likes');
        $this->tap($member, 'l:photos:'.$liker->public_id);

        $this->assertCount(0, $this->telegramCalls('sendMediaGroup'));
        $this->assertStringNotContainsString($liker->profile->display_name, json_encode($this->telegramCalls()));
    }
}
