<?php

namespace Tests\Feature\Bot;

use App\Models\AccountDeletionRequest;
use App\Models\AdCampaign;
use App\Models\DatingMatch;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Monetization\Membership;
use App\Monetization\PaymentProcessor;
use App\Monetization\Reconciliation;
use App\Monetization\RefundService;
use App\Services\AccountDeletionService;
use App\Services\LikeService;
use App\Services\Settings;
use App\Services\TelegramContact;
use Illuminate\Support\Facades\Http;

/** Regression tests for the findings of review pass 2. */
class ReviewPass2Test extends MonetizationTestCase
{
    private function subscribed(User $member): array
    {
        $this->openShop();
        $order = $this->order($member, 'premium_monthly');
        $charge = $this->pay($member, $order);

        return [$order, $charge, Subscription::query()->sole()];
    }

    public function test_reconciliation_resumes_from_its_cursor(): void
    {
        cache()->forever(Reconciliation::CURSOR_KEY, 2600);
        app(Reconciliation::class)->run();

        $calls = $this->telegramCalls('getStarTransactions');
        $this->assertSame(2100, (int) $calls[0][1]['offset']);
        // Nothing returned: the cursor stays where the scan ended.
        $this->assertSame(2100, (int) cache()->get(Reconciliation::CURSOR_KEY));
    }

    public function test_reconciliation_never_reruns_unmatched_or_refunded_events(): void
    {
        PaymentEvent::query()->create(['type' => 'payment', 'event_key' => 'pay:settled-1', 'telegram_user_id' => 1, 'invoice_payload' => 'x',
            'currency' => 'XTR', 'total_amount' => 10, 'telegram_payment_charge_id' => 'settled-1', 'status' => 'refunded']);
        $this->fakeBotApi(['telegram.test/*/getStarTransactions' => Http::response(['ok' => true, 'result' => ['transactions' => [[
            'id' => 'settled-1', 'amount' => 10, 'date' => time(), 'source' => ['type' => 'user', 'transaction_type' => 'invoice_payment', 'user' => ['id' => 1], 'invoice_payload' => 'x'],
        ]]]])]);

        app(Reconciliation::class)->run();
        $this->assertSame('refunded', PaymentEvent::query()->sole()->status);
        $this->assertSame('duplicate', app(PaymentProcessor::class)->process(PaymentEvent::query()->sole()));
    }

    public function test_contact_check_handles_permanent_and_temporary_errors(): void
    {
        $member = User::factory()->member()->create(['telegram_username' => 'old_name', 'contact_checked_at' => null]);
        $this->fakeBotApi(['telegram.test/*/getChat' => Http::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500)]);
        $this->assertSame('username', app(TelegramContact::class)->check($member));
        $this->assertSame('old_name', $member->fresh()->telegram_username);

        $this->fakeBotApi(['telegram.test/*/getChat' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400)]);
        $this->assertNull(app(TelegramContact::class)->check($member->fresh()));
        $this->assertNull($member->fresh()->telegram_username);
        $this->assertNotNull($member->fresh()->contact_checked_at);
    }

    public function test_refused_profile_link_is_never_sent_again(): void
    {
        $this->openPremiumSections();
        $ara = User::factory()->member(['gender' => 'man'])->create(['telegram_username' => 'ara_x']);
        $anna = User::factory()->member()->create(['telegram_username' => null, 'contact_method' => 'link', 'contact_checked_at' => now()]);
        app(LikeService::class)->like($ara, $anna);
        app(LikeService::class)->like($anna, $ara);
        $match = DatingMatch::query()->sole();
        $this->fakeBotApi(['telegram.test/*/sendPhoto' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED'], 400)
            ->push(['ok' => true, 'result' => ['message_id' => 9]])]);

        // getChat (default fake) still reports a link; the card is resent without it anyway.
        $this->tap($ara, 'm:view:'.$match->public_id);
        $calls = $this->telegramCalls('sendPhoto');
        $this->assertCount(2, $calls);
        $this->assertStringNotContainsString('tg://user', json_encode($calls[1][1]));
    }

    public function test_charge_after_a_refund_gives_premium_again(): void
    {
        $member = User::factory()->member()->create();
        [$order, $charge, $subscription] = $this->subscribed($member);
        app(RefundService::class)->apply(Payment::query()->where('telegram_payment_charge_id', $charge)->sole(), 'admin', null, 'test');
        $this->assertSame('refunded', $subscription->fresh()->status);

        $this->pay($member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(30)->getTimestamp()]);
        $this->assertTrue(app(Membership::class)->isPremium($member->fresh()));
    }

    public function test_late_event_for_an_earlier_charge_keeps_the_cancellation(): void
    {
        $member = User::factory()->member()->create();
        [$order, , $subscription] = $this->subscribed($member);
        $subscription->update(['auto_renew' => false, 'status' => 'cancelled', 'cancelled_at' => now()]);

        // Charged 3 days ago (period ends in 27 days), delivered only now.
        $this->pay($member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(27)->getTimestamp()]);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('cancelled', $subscription->fresh()->status);
    }

    public function test_second_open_invoice_is_refused_even_before_the_first_is_paid(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $a = $this->order($member, 'premium_monthly');
        $b = $this->order($member, 'premium_monthly');

        $this->preCheckout($member, $a);
        $this->assertTrue($this->lastPreCheckoutAnswer()[0]);
        $this->preCheckout($member, $b);
        $this->assertFalse($this->lastPreCheckoutAnswer()[0]);
        $this->assertSame('cancelled', $b->fresh()->status);
    }

    public function test_refund_ends_premium_only_for_the_charge_funding_the_current_period(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $order = $this->order($member, 'premium_monthly');
        // Out of order: the renewal (period to +60 days) is recorded before the first charge (+30 days).
        $this->pay($member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(60)->getTimestamp()]);
        $first = $this->pay($member, $order);
        $subscription = Subscription::query()->sole();

        app(RefundService::class)->apply(Payment::query()->where('telegram_payment_charge_id', $first)->sole(), 'admin', null, 'test');
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertTrue(app(Membership::class)->isPremium($member->fresh()));
    }

    public function test_purge_waits_for_a_later_account_still_in_its_retention_window(): void
    {
        $hash = str_repeat('a', 64);
        $a = User::factory()->create(['status' => 'deleted', 'identity_hash' => $hash, 'telegram_id' => null]);
        $b = User::factory()->create(['status' => 'deleted', 'identity_hash' => $hash, 'telegram_id' => null]);
        AccountDeletionRequest::query()->create(['user_id' => $a->id, 'identity_hash' => $hash, 'status' => 'completed', 'requested_at' => now()->subDays(91), 'purge_after' => now()->subDay()]);
        AccountDeletionRequest::query()->create(['user_id' => $b->id, 'identity_hash' => $hash, 'status' => 'completed', 'requested_at' => now()->subDays(5), 'purge_after' => now()->addDays(85)]);
        app(Balances::class)->credit($hash, 'extra_likes', 20, 'purchase', null, 'test-b');

        app(AccountDeletionService::class)->purgeExpired();
        $this->assertSame(20, app(Balances::class)->get($hash, 'extra_likes'));
    }

    public function test_renewal_retry_ignores_subscriptions_telegram_no_longer_renews(): void
    {
        $gone = User::factory()->create(['status' => 'deleted', 'telegram_id' => null]);
        Subscription::query()->create(['user_id' => $gone->id, 'identity_hash' => $gone->identity_hash, 'source' => 'stars', 'status' => 'expired',
            'auto_renew' => true, 'telegram_payment_charge_id' => 'old-charge', 'started_at' => now()->subDays(90), 'current_period_end' => now()->subDays(30)]);

        $this->assertSame(0, app(AccountDeletionService::class)->retryStoppingRenewals());
    }

    public function test_image_ad_with_a_missing_file_is_shown_as_text(): void
    {
        app(Settings::class)->set('ads.interval', 3);
        app(Features::class)->set('ads', 'enabled', null);
        AdCampaign::query()->create(['name' => 'X', 'status' => 'approved', 'kind' => 'image', 'image_path' => 'ads/missing.jpg', 'text' => 'Missing image ad', 'max_per_user_per_day' => 5]);
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        User::factory()->count(3)->member([], ['interested_in' => 'men'])->create();

        $this->sendText($viewer, '/search');
        for ($i = 1; $i < 3; $i++) {
            $this->tap($viewer, 'd:skip:'.$viewer->conversationState()->first()->data['candidate']);
        }
        $this->assertSent('Missing image ad', $viewer);
    }

    public function test_premium_comparison_lists_only_switched_on_features(): void
    {
        $this->openShop(); // the Premium-only lines apply while Premium is on sale
        $member = User::factory()->member()->create();
        $features = app(Features::class);
        $features->set('undo_skip', 'everyone', null);
        $features->set('who_liked_me', 'premium', null);

        $this->tap($member, 'pm:cmp');
        $this->assertSent('See who liked you', $member);
        $this->assertNotSent('Undo your last skip', $member);
    }
}
