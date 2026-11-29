<?php

namespace Tests\Feature\Bot;

use App\Enums\ModerationStatus;
use App\Models\AdminUser;
use App\Models\City;
use App\Models\FinancialAuditLog;
use App\Models\Like;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Features;
use App\Monetization\SubscriptionService;
use App\Services\AccountDeletionService;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\TelegramContact;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Regression tests for the full-project audit, pass 3. */
class AuditPass3Test extends MonetizationTestCase
{
    public function test_contact_check_never_writes_onto_an_account_deleted_meanwhile(): void
    {
        $member = User::factory()->member()->create(['telegram_username' => 'old', 'contact_checked_at' => null]);
        $stale = User::query()->find($member->id);
        app(AccountDeletionService::class)->delete($member);
        // Telegram still answers for the (deleted) account's old Telegram id.
        $this->fakeBotApi(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private', 'username' => 'back_again']])]);

        $this->assertNull(app(TelegramContact::class)->check($stale, true));
        $this->assertNull($member->fresh()->telegram_username);
        $this->assertNull($member->fresh()->contact_method);
    }

    public function test_deletion_revokes_complimentary_premium_atomically_and_audited(): void
    {
        $member = User::factory()->member()->create();
        $this->premium($member, 200);
        app(AccountDeletionService::class)->delete($member);

        $this->assertSame('revoked', Subscription::query()->sole()->status);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'subscription.revoke')->exists());
    }

    public function test_complimentary_grant_is_refused_for_an_account_deleted_meanwhile(): void
    {
        $member = User::factory()->member()->create();
        $stale = User::query()->find($member->id);
        app(AccountDeletionService::class)->delete($member);
        $admin = AdminUser::factory()->create();

        $this->expectException(HttpException::class);
        app(SubscriptionService::class)->grantComplimentary($stale, 30, $admin, null);
    }

    public function test_premium_only_likes_list_is_not_sold_to_a_member_under_review(): void
    {
        app(Features::class)->set('who_liked_me', 'premium', null);
        $member = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        $member->profile->update(['moderation_status' => ModerationStatus::Rejected]);
        $liker = User::factory()->member([], ['interested_in' => 'men'])->create();
        Like::query()->create(['liker_id' => $liker->id, 'liked_id' => $member->id, 'usage_date' => now()->toDateString(), 'created_at' => now()]);

        $this->sendText($member, '/likes');
        $this->assertStringNotContainsString('pm:main', json_encode($this->telegramCalls('sendMessage')));
    }

    public function test_city_filter_from_another_country_is_ignored(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        User::factory()->member([], ['interested_in' => 'men'])->create();
        app(Features::class)->set('filter_city', 'everyone', null);
        $foreign = City::query()->create(['country_code' => $viewer->profile->country_code === 'GE' ? 'AM' : 'GE',
            'name_en' => 'Elsewhere', 'name_hy' => 'Elsewhere', 'name_ru' => 'Elsewhere', 'latitude' => 41.7, 'longitude' => 44.8, 'population' => 1000]);
        $viewer->preferences->update(['filter_city_id' => $foreign->id]);

        $this->assertNotNull(app(DiscoveryService::class)->next($viewer->fresh(['profile', 'preferences'])));
    }

    public function test_like_notifications_respect_a_disabled_likes_list(): void
    {
        app(Features::class)->set('who_liked_me', 'disabled', null);
        $member = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        $liker = User::factory()->member([], ['interested_in' => 'men'])->create();
        app(LikeService::class)->like($liker, $member);

        $this->assertNotSent('liked you', $member);
        $this->assertStringNotContainsString('menu:likes', json_encode($this->telegramCalls('sendMessage')));
    }

    public function test_expired_complimentary_premium_of_a_deleted_account_cannot_be_extended(): void
    {
        $member = User::factory()->member()->create();
        $subscription = $this->premium($member, 1);
        $subscription->update(['status' => 'expired', 'current_period_end' => now()->subDay()]);
        app(AccountDeletionService::class)->delete($member);

        try {
            app(SubscriptionService::class)->extend($subscription, 30, AdminUser::factory()->create());
            $this->fail('extend should have been refused');
        } catch (HttpException) {
        }
        $this->assertSame('expired', $subscription->fresh()->status);
    }
}
