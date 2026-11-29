<?php

namespace Tests\Feature\Bot;

use App\Models\AccountDeletionRequest;
use App\Models\DatingMatch;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\BoostService;
use App\Monetization\InvoicePayload;
use App\Monetization\OrderService;
use App\Services\AccountDeletionService;
use App\Services\DataExportService;
use App\Services\LikeService;
use App\Services\TelegramContact;
use Illuminate\Support\Facades\Http;

/** Regression tests for the bot, contact and payment findings of review pass 1. */
class ReviewPass1Test extends MonetizationTestCase
{
    private function pair(array $anna = []): array
    {
        $ara = User::factory()->member(['gender' => 'man', 'display_name' => 'Ara'])->create(['telegram_username' => 'ara_real']);
        $annaUser = User::factory()->member(['display_name' => 'Anna'])->create($anna + ['telegram_username' => 'anna_real']);
        app(LikeService::class)->like($ara, $annaUser);
        app(LikeService::class)->like($annaUser, $ara);

        return [$ara, $annaUser, DatingMatch::query()->firstOrFail()];
    }

    private function lastCard(): array
    {
        return collect($this->telegramCalls('sendPhoto'))->last()[1];
    }

    // --- Telegram contact -------------------------------------------------------------------------

    public function test_contact_of_a_member_without_consent_is_never_shown(): void
    {
        $this->openPremiumSections();
        [$ara, $anna, $match] = $this->pair();
        // A chat-era member who never agreed to contact sharing.
        $anna->update(['contact_consent_at' => null]);

        $this->tap($ara, 'm:view:'.$match->public_id);
        $card = json_encode($this->lastCard());
        $this->assertStringNotContainsString('anna_real', $card);
        $this->assertStringNotContainsString('t.me', $card);
        $this->assertStringNotContainsString('tg://user', $card);
    }

    public function test_changed_or_removed_username_is_rechecked_with_telegram(): void
    {
        $this->openPremiumSections();
        [$ara, $anna, $match] = $this->pair();
        $anna->update(['contact_checked_at' => now()->subHours(2)]);
        $this->fakeBotApi(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private', 'username' => 'anna_new']])]);
        $this->tap($ara, 'm:view:'.$match->public_id);
        $this->assertSame('https://t.me/anna_new', $this->lastCard()['reply_markup']['inline_keyboard'][0][0]['url']);

        // Username removed and forwards restricted: no stale t.me link is handed out.
        User::query()->whereKey($anna->id)->update(['contact_checked_at' => now()->subHours(2)]);
        $this->fakeBotApi(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private', 'has_private_forwards' => true]])]);
        $this->tap($ara, 'm:view:'.$match->public_id);
        $this->assertStringNotContainsString('anna_new', json_encode($this->lastCard()));
        $this->assertNull($anna->fresh()->contact_method);
    }

    public function test_profile_link_works_when_telegram_omits_has_private_forwards(): void
    {
        [, $anna] = $this->pair(['telegram_username' => null]);
        $anna->update(['contact_checked_at' => null]);
        $this->fakeBotApi(['telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private']])]);

        $this->assertSame('link', app(TelegramContact::class)->check($anna->fresh()));
    }

    public function test_link_refused_for_privacy_reasons_still_shows_the_match(): void
    {
        $this->openPremiumSections();
        [$ara, $anna, $match] = $this->pair(['telegram_username' => null]);
        $anna->update(['contact_method' => 'link', 'contact_checked_at' => now()]);
        $this->fakeBotApi([
            'telegram.test/*/getChat' => Http::response(['ok' => true, 'result' => ['id' => 1, 'type' => 'private', 'has_private_forwards' => true]]),
            'telegram.test/*/sendPhoto' => Http::sequence()
                ->push(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED'], 400)
                ->push(['ok' => true, 'result' => ['message_id' => 5]]),
        ]);

        $this->tap($ara, 'm:view:'.$match->public_id);

        $calls = $this->telegramCalls('sendPhoto');
        $this->assertCount(2, $calls);
        $this->assertStringNotContainsString('tg://user', json_encode($calls[1][1]));
        $this->assertNull($anna->fresh()->contact_method);
    }

    public function test_like_without_contact_shows_the_contact_step(): void
    {
        [$ara, $anna] = $this->pair();
        $other = User::factory()->member(['display_name' => 'Lilit'])->create();
        $ara->update(['contact_consent_at' => null]);

        $this->tap($ara, 'd:like:'.$other->public_id);
        $this->assertSent('shown <b>only</b> to people you have a mutual match with', $ara);
    }

    public function test_leaving_the_height_prompt_clears_it(): void
    {
        $member = User::factory()->member()->create();
        $this->tap($member, 'p:hgt');
        $this->assertSame('height', $member->conversationState()->first()?->step);
        $this->tap($member, 'p:det');
        $this->assertNull($member->conversationState()->first());
    }

    public function test_export_has_profile_details_and_no_chat_preference(): void
    {
        $member = User::factory()->member()->create();
        $member->profile->update(['intention' => 'serious', 'height_cm' => 175]);
        $export = app(DataExportService::class)->export($member->fresh());

        $this->assertSame('serious', $export['profile']['intention']);
        $this->assertSame(175, $export['profile']['height_cm']);
        $this->assertArrayHasKey('filters', $export['preferences']);
        $this->assertArrayNotHasKey('messages', (array) $export['notification_preferences']);
    }

    // --- boosts -------------------------------------------------------------------------------------

    public function test_boost_cannot_be_bought_while_the_profile_is_not_shown(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create(['contact_consent_at' => null]);
        [$status] = app(OrderService::class)->create($member, $this->product('boost_30m'));

        $this->assertSame('not_visible', $status);
    }

    public function test_boosts_queue_after_all_boosts_already_bought(): void
    {
        $this->freezeTime(); // exact timestamps below (PHPUnit 12 has no delta argument on assertEquals)
        $member = User::factory()->member()->create();
        $boosts = app(BoostService::class);
        $boosts->activate($member, 30, 'purchase');
        $boosts->activate($member, 1440, 'purchase');
        $third = $boosts->activate($member, 30, 'purchase');

        $this->assertSame(now()->addMinutes(30 + 1440)->getTimestamp(), $third->starts_at->getTimestamp());
        $this->assertSame(1500, $boosts->remainingMinutes($member));
    }

    // --- payments -----------------------------------------------------------------------------------

    public function test_second_open_subscription_invoice_is_refused_at_checkout(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $first = $this->order($member, 'premium_monthly');
        $second = $this->order($member, 'premium_monthly');
        $this->pay($member, $first);

        $this->preCheckout($member, $second);
        $this->assertFalse($this->lastPreCheckoutAnswer()[0]);
        $this->assertSame(1, Subscription::query()->count());
    }

    public function test_late_charge_for_an_elapsed_period_adds_no_time(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $order = $this->order($member, 'premium_monthly');
        $this->pay($member, $order);
        $end = Subscription::query()->sole()->current_period_end;

        $this->pay($member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->subDay()->getTimestamp()]);
        $this->assertEquals($end->getTimestamp(), Subscription::query()->sole()->current_period_end->getTimestamp());
    }

    public function test_renewal_charge_turns_renewal_back_on(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $order = $this->order($member, 'premium_monthly');
        $this->pay($member, $order);
        $subscription = Subscription::query()->sole();
        $subscription->update(['auto_renew' => false, 'status' => 'cancelled', 'cancelled_at' => now()]);

        $this->pay($member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(60)->getTimestamp()]);
        $subscription->refresh();
        $this->assertTrue($subscription->auto_renew);
        $this->assertSame('active', $subscription->status);
    }

    public function test_refund_that_arrives_before_the_payment_is_applied(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $order = $this->order($member, 'super_likes_5');
        $this->refundMessage($member, $order, 'charge-early');
        $this->assertSame('unmatched', PaymentEvent::query()->where('event_key', 'refund:charge-early')->value('status'));

        $this->pay($member, $order, ['telegram_payment_charge_id' => 'charge-early']);

        $this->assertSame('refunded', Payment::query()->where('telegram_payment_charge_id', 'charge-early')->value('status'));
        $this->assertSame(0, app(Balances::class)->get($member->identity_hash, 'super_likes'));
        $this->assertSame('processed', PaymentEvent::query()->where('event_key', 'refund:charge-early')->value('status'));
    }

    public function test_payload_signed_with_a_previous_app_key_still_verifies(): void
    {
        $payload = InvoicePayload::make('abcdefabcdef12');
        $old = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);

        $this->assertSame('abcdefabcdef12', InvoicePayload::parse($payload));
        config(['app.previous_keys' => []]);
        $this->assertNull(InvoicePayload::parse($payload));
    }

    public function test_purge_keeps_the_purchases_of_a_re_registered_member(): void
    {
        $live = User::factory()->member()->create();
        $old = User::factory()->create(['status' => 'deleted', 'identity_hash' => $live->identity_hash, 'telegram_id' => null]);
        AccountDeletionRequest::query()->create(['user_id' => $old->id, 'identity_hash' => $live->identity_hash, 'status' => 'completed',
            'requested_at' => now()->subDays(100), 'completed_at' => now()->subDays(100), 'purge_after' => now()->subDay()]);
        app(Balances::class)->credit($live->identity_hash, 'extra_likes', 50, 'purchase', null, 'test-credit');

        app(AccountDeletionService::class)->purgeExpired();

        $this->assertNull(User::query()->find($old->id));
        $this->assertSame(50, app(Balances::class)->get($live->identity_hash, 'extra_likes'));
    }

    public function test_renewal_of_a_deleted_account_is_stopped_on_retry(): void
    {
        $gone = User::factory()->create(['status' => 'deleted', 'telegram_id' => null]);
        $payment = Payment::query()->create([
            'public_id' => 'payretry0000001', 'user_id' => $gone->id, 'identity_hash' => $gone->identity_hash, 'telegram_user_id' => 555123,
            'kind' => 'subscription', 'quantity' => 1, 'currency' => 'XTR', 'stars' => 100, 'telegram_payment_charge_id' => 'charge-retry',
            'status' => 'paid', 'paid_at' => now(), 'is_recurring' => true, 'is_first_recurring' => true,
        ]);
        Subscription::query()->create(['user_id' => $gone->id, 'identity_hash' => $gone->identity_hash, 'source' => 'stars', 'status' => 'active',
            'auto_renew' => true, 'telegram_payment_charge_id' => $payment->telegram_payment_charge_id, 'started_at' => now(), 'current_period_end' => now()->addDays(20)]);

        $this->assertSame(1, app(AccountDeletionService::class)->retryStoppingRenewals());
        $this->assertCount(1, $this->telegramCalls('editUserStarSubscription'));
        $this->assertFalse(Subscription::query()->sole()->auto_renew);
    }
}
