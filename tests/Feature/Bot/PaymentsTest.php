<?php

namespace Tests\Feature\Bot;

use App\Models\AdminUser;
use App\Models\Balance;
use App\Models\DatingMatch;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\Refund;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\BoostService;
use App\Monetization\Catalog;
use App\Monetization\Features;
use App\Monetization\InvoicePayload;
use App\Monetization\Membership;
use App\Monetization\OrderService;
use App\Monetization\PaymentProcessor;
use App\Monetization\Reconciliation;
use App\Monetization\RefundService;
use App\Services\AccountDeletionService;
use App\Services\LikeService;
use App\Services\MatchService;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class PaymentsTest extends MonetizationTestCase
{
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->member()->create();
    }

    private function admin(): AdminUser
    {
        return AdminUser::factory()->role('super_admin')->create();
    }

    // --- defaults and switches ---------------------------------------------------------------------

    public function test_purchases_are_closed_by_default(): void
    {
        $this->assertFalse(app(Features::class)->paymentsOpen());
        [$status] = app(OrderService::class)->create($this->member, $this->product('premium_monthly'));
        $this->assertSame('closed', $status);
        $this->assertSame(0, PaymentOrder::query()->count());
    }

    public function test_inactive_product_and_emergency_stop_block_new_orders(): void
    {
        $this->openShop();
        $this->product('extra_likes_10')->update(['is_active' => false]);
        $this->assertSame('closed', app(OrderService::class)->create($this->member, $this->product('extra_likes_10'))[0]);

        app(Features::class)->set('emergency_stop', 'enabled', null);
        $this->assertSame('closed', app(OrderService::class)->create($this->member, $this->product('extra_likes_20'))[0]);
    }

    // --- invoices ----------------------------------------------------------------------------------

    public function test_subscription_uses_an_invoice_link_and_one_time_items_use_send_invoice(): void
    {
        $this->openShop();
        $this->tap($this->member, 'pm:ok:premium_monthly');
        $link = $this->telegramCalls('createInvoiceLink')[0][1];
        $this->assertSame('XTR', $link['currency']);
        $this->assertSame('', $link['provider_token']);
        $this->assertSame(2592000, $link['subscription_period']);
        $this->assertSame(100, $link['prices'][0]['amount']);
        $this->assertNotNull(InvoicePayload::parse($link['payload']));

        $this->tap($this->member, 'pm:ok:extra_likes_10');
        $invoice = $this->telegramCalls('sendInvoice')[0][1];
        $this->assertSame('XTR', $invoice['currency']);
        $this->assertSame(15, $invoice['prices'][0]['amount']);
        $this->assertArrayNotHasKey('subscription_period', $invoice);

        // A button press alone grants nothing.
        $this->assertFalse(app(Membership::class)->isPremium($this->member));
        $this->assertSame(0, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
        $this->assertDatabaseHas('legal_consents', ['user_id' => $this->member->id, 'document' => 'purchase_terms']);
    }

    public function test_terms_with_price_period_and_cancellation_are_shown_before_purchase(): void
    {
        $this->openShop();
        $this->tap($this->member, 'pm:buy:premium_monthly');

        $this->assertSent('100 Telegram Stars every 30 days', $this->member);
        $this->assertSent('renews automatically', $this->member);
        $this->assertSent('Settings → My Stars → Subscriptions', $this->member);
        $this->assertSame([], $this->telegramCalls('createInvoiceLink'));
    }

    // --- pre-checkout --------------------------------------------------------------------------------

    public function test_pre_checkout_accepts_a_valid_order(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $this->preCheckout($this->member, $order);

        $this->assertSame([true, null], $this->lastPreCheckoutAnswer());
    }

    public function test_pre_checkout_rejects_manipulated_or_invalid_checkouts(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $other = User::factory()->member()->create();

        $cases = [
            'wrong amount' => [$this->member, ['total_amount' => 1]],
            'wrong currency' => [$this->member, ['currency' => 'USD']],
            'forged payload' => [$this->member, ['invoice_payload' => 'lv1:'.$order->public_id.':'.str_repeat('0', 32)]],
            'garbage payload' => [$this->member, ['invoice_payload' => 'hello']],
            'someone else' => [$other, []],
        ];
        foreach ($cases as $name => [$who, $overrides]) {
            $this->preCheckout($who, $order, $overrides);
            $this->assertFalse($this->lastPreCheckoutAnswer()[0], $name);
            $this->assertNotEmpty($this->lastPreCheckoutAnswer()[1], $name);
        }
    }

    public function test_pre_checkout_rejects_expired_orders_and_respects_the_emergency_stop(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_10');
        $this->travel(2)->hours();
        $this->preCheckout($this->member, $order);
        $this->assertFalse($this->lastPreCheckoutAnswer()[0]);

        $this->travelBack();
        $fresh = $this->order($this->member, 'extra_likes_20');
        app(Features::class)->set('emergency_stop', 'enabled', null);
        $this->preCheckout($this->member, $fresh);
        $this->assertFalse($this->lastPreCheckoutAnswer()[0]);
    }

    public function test_turning_off_new_purchases_does_not_block_an_order_already_started(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_10');
        app(Features::class)->set('payments', 'disabled', null);

        $this->preCheckout($this->member, $order);
        $this->assertTrue($this->lastPreCheckoutAnswer()[0]);
        $this->pay($this->member, $order);
        $this->assertSame(10, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
    }

    // --- successful payments -------------------------------------------------------------------------

    public function test_successful_payment_activates_premium_once(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $charge = $this->pay($this->member, $order);

        $subscription = app(Membership::class)->current($this->member);
        $this->assertNotNull($subscription);
        $this->assertSame('stars', $subscription->source);
        $this->assertTrue($subscription->auto_renew);
        $this->assertSame($charge, $subscription->telegram_payment_charge_id);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $subscription->current_period_end->getTimestamp(), 5);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, app(Balances::class)->get($this->member->identity_hash, 'boost_credits'));
        $this->assertSent('Welcome to Premium', $this->member);
        $this->assertDatabaseHas('financial_audit_logs', ['action' => 'payment.received']);
    }

    public function test_the_same_payment_update_delivered_twice_grants_once(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_10');
        $charge = $this->pay($this->member, $order);
        $this->pay($this->member, $order, ['telegram_payment_charge_id' => $charge]);
        app(PaymentProcessor::class)->process(PaymentEvent::query()->firstOrFail());

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(10, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
        $this->assertSame(1, PaymentEvent::query()->count());
    }

    public function test_payments_that_do_not_match_the_order_are_never_granted(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_10');
        $other = User::factory()->member()->create();

        $this->pay($this->member, $order, ['total_amount' => 1]);
        $this->pay($this->member, $order, ['currency' => 'USD']);
        $this->pay($this->member, $order, ['invoice_payload' => 'lv1:'.$order->public_id.':'.str_repeat('a', 32)]);
        $this->pay($other, $order);

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(4, PaymentEvent::query()->where('status', 'unmatched')->count());
        $this->assertSame(0, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
        $this->assertSame(0, app(Balances::class)->get($other->identity_hash, 'extra_likes'));
    }

    public function test_one_time_products_are_granted(): void
    {
        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'super_likes_5'));
        $this->pay($this->member, $this->order($this->member, 'boost_30m'));

        $this->assertSame(5, app(Balances::class)->get($this->member->identity_hash, 'super_likes'));
        $boost = app(BoostService::class)->active($this->member);
        $this->assertNotNull($boost);
        $this->assertSame(30, $boost->minutes);
    }

    public function test_price_change_does_not_affect_an_order_already_created(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        app(Catalog::class)->setPrice($this->product('premium_monthly'), 250, null);

        $this->assertSame(100, $order->fresh()->stars);
        $this->preCheckout($this->member, $order);
        $this->assertTrue($this->lastPreCheckoutAnswer()[0]);
        $this->assertSame(250, $this->order(User::factory()->member()->create(), 'premium_monthly')->stars);
    }

    // --- subscriptions -------------------------------------------------------------------------------

    public function test_renewal_extends_and_out_of_order_events_never_shorten(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $this->pay($this->member, $order);
        $first = Subscription::query()->firstOrFail()->current_period_end;

        $this->pay($this->member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(60)->getTimestamp()]);
        $renewed = Subscription::query()->firstOrFail()->current_period_end;
        $this->assertTrue($renewed->gt($first->copy()->addDays(29)));
        $this->assertSame(1, Subscription::query()->count());

        // A delayed older event cannot move the end back.
        $this->pay($this->member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(30)->getTimestamp()]);
        $this->assertTrue(Subscription::query()->firstOrFail()->current_period_end->gte($renewed));
        $this->assertSame(3, Payment::query()->count());
    }

    public function test_renewal_arriving_before_the_first_payment_is_merged(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $this->pay($this->member, $order, ['is_recurring' => true, 'is_first_recurring' => false, 'subscription_expiration_date' => now()->addDays(60)->getTimestamp()]);
        $firstCharge = $this->pay($this->member, $order);

        $this->assertSame(1, Subscription::query()->count());
        $this->assertSame($firstCharge, Subscription::query()->first()->telegram_payment_charge_id);
    }

    public function test_cancelling_renewal_keeps_premium_until_the_end(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $charge = $this->pay($this->member, $order);

        $this->tap($this->member, 'pm:cancel');
        $call = $this->telegramCalls('editUserStarSubscription')[0][1];
        $this->assertSame($charge, $call['telegram_payment_charge_id']);
        $this->assertTrue($call['is_canceled']);
        $subscription = Subscription::query()->first();
        $this->assertFalse($subscription->auto_renew);
        $this->assertSame('cancelled', $subscription->status);
        $this->assertTrue(app(Membership::class)->isPremium($this->member));

        // After the paid period (no grace for a cancelled subscription) Premium ends.
        $this->travel(31)->days();
        $this->assertFalse(app(Membership::class)->isPremium($this->member));
    }

    public function test_cancellation_reported_by_telegram_is_applied(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $this->pay($this->member, $order);

        $this->sendUpdate(['update_id' => $this->nextUpdateId(), 'subscription' => [
            'user' => ['id' => $this->member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'invoice_payload' => InvoicePayload::make($order->public_id), 'state' => 'canceled',
        ]]);

        $this->assertFalse(Subscription::query()->first()->auto_renew);
    }

    public function test_missing_renewal_expires_after_the_grace_period(): void
    {
        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'premium_monthly'));

        $this->travel(30)->days();
        $this->travel(6)->hours();
        $this->assertTrue(app(Membership::class)->isPremium($this->member), 'within the renewal grace period');
        $this->travel(1)->days();
        $this->assertFalse(app(Membership::class)->isPremium($this->member));

        $this->artisan('lovmi:maintain payments')->assertSuccessful();
        $this->assertSame('expired', Subscription::query()->first()->status);
        $this->assertSent('Your Premium has ended', $this->member);
    }

    public function test_expiry_never_touches_matches_or_conversations(): void
    {
        $other = User::factory()->member(['gender' => 'man'])->create();
        $this->premium($this->member, 1);
        app(LikeService::class)->like($this->member, $other);
        app(LikeService::class)->like($other, $this->member);

        $this->travel(2)->days();
        $this->artisan('lovmi:maintain payments')->assertSuccessful();

        $this->assertSame(1, app(MatchService::class)->activeFor($this->member)->count());
        $this->assertNotNull(app(MatchService::class)->partnerFor($this->member, DatingMatch::query()->first()));
    }

    // --- refunds ---------------------------------------------------------------------------------------

    public function test_admin_refund_returns_stars_and_ends_premium(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'premium_monthly');
        $charge = $this->pay($this->member, $order);
        $payment = Payment::query()->firstOrFail();

        $this->assertSame('refunded', app(RefundService::class)->refund($payment, $this->admin(), 'Customer request'));

        $refund = $this->telegramCalls('refundStarPayment')[0][1];
        $this->assertSame($charge, $refund['telegram_payment_charge_id']);
        $this->assertSame($this->member->telegram_id, $refund['user_id']);
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertFalse(app(Membership::class)->isPremium($this->member));
        $this->assertSame(0, app(Balances::class)->get($this->member->identity_hash, 'boost_credits'));
        $this->assertSame('already_refunded', app(RefundService::class)->refund($payment, $this->admin(), 'again'));
    }

    public function test_refund_takes_back_only_unused_units(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'super_likes_5');
        $this->pay($this->member, $order);
        app(Balances::class)->debit($this->member->identity_hash, 'super_likes', 2, 'super_like');

        app(RefundService::class)->refund(Payment::query()->firstOrFail(), $this->admin(), 'x');

        $this->assertSame(0, app(Balances::class)->get($this->member->identity_hash, 'super_likes'));
        $this->assertSame(['taken_back' => 3, 'already_used' => 2], Refund::query()->first()->adjustments);
    }

    public function test_failed_telegram_refund_changes_nothing(): void
    {
        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'extra_likes_10'));
        $this->fakeBotApi(['telegram.test/*/refundStarPayment' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: CHARGE_ALREADY_REFUNDED'], 400)]);

        $this->assertSame('telegram_failed', app(RefundService::class)->refund(Payment::query()->firstOrFail(), $this->admin(), 'x'));
        $this->assertSame('paid', Payment::query()->first()->status);
        $this->assertSame(10, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
    }

    public function test_refund_reported_by_telegram_is_applied_once(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_20');
        $charge = $this->pay($this->member, $order);

        $this->refundMessage($this->member, $order, $charge);
        $this->refundMessage($this->member, $order, $charge);
        app(RefundService::class)->apply(Payment::query()->first(), 'admin', null, 'duplicate attempt');

        $this->assertSame(1, Refund::query()->count());
        $this->assertSame(0, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
    }

    // --- recovery and reconciliation ------------------------------------------------------------------

    public function test_interrupted_processing_is_retried_and_granted_once(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_10');
        $real = app(Balances::class);
        $this->app->instance(Balances::class, new class extends Balances
        {
            public function credit(string $identityHash, string $kind, int $amount, string $reason, ?int $paymentId = null, ?string $idempotencyKey = null): bool
            {
                throw new \RuntimeException('database hiccup');
            }
        });
        $this->app->forgetInstance(PaymentProcessor::class);
        $this->pay($this->member, $order);

        $this->assertSame('failed', PaymentEvent::query()->first()->status);
        $this->assertSame(0, Payment::query()->count(), 'the whole payment transaction rolled back');

        $this->app->instance(Balances::class, $real);
        $this->app->forgetInstance(PaymentProcessor::class);
        $this->travel(2)->minutes();
        $this->artisan('lovmi:maintain payments')->assertSuccessful();

        $this->assertSame('processed', PaymentEvent::query()->first()->status);
        $this->assertSame(10, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
        $this->artisan('lovmi:maintain payments')->assertSuccessful();
        $this->assertSame(10, app(Balances::class)->get($this->member->identity_hash, 'extra_likes'));
    }

    public function test_reconciliation_recovers_a_payment_whose_update_was_lost(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'super_likes_1');
        $this->fakeBotApi(['telegram.test/*/getStarTransactions' => Http::response(['ok' => true, 'result' => ['transactions' => [[
            'id' => 'lost-charge-1', 'amount' => $order->stars, 'date' => time(),
            'source' => ['type' => 'user', 'transaction_type' => 'invoice_payment', 'user' => ['id' => $this->member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
                'invoice_payload' => InvoicePayload::make($order->public_id)],
        ]]]])]);

        $result = app(Reconciliation::class)->run();

        $this->assertSame(1, $result['recovered']);
        $this->assertSame(1, app(Balances::class)->get($this->member->identity_hash, 'super_likes'));
        $this->assertSame(0, app(Reconciliation::class)->run()['recovered']);
    }

    // --- bot interface --------------------------------------------------------------------------------

    public function test_premium_screen_history_and_paysupport(): void
    {
        $this->sendText($this->member, '/premium');
        $this->assertSent('Lovmi Premium', $this->member);
        $this->assertSent('Purchases are not available right now', $this->member);

        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'extra_likes_10'));
        $this->tap($this->member, 'pm:hist');
        $this->assertSent('10 extra likes · 15 ⭐ · paid', $this->member);

        // /paysupport works even for a banned member.
        $this->member->update(['status' => 'banned']);
        $this->sendText($this->member, '/paysupport');
        $this->assertSent('Help with payments', $this->member);
    }

    public function test_balances_cannot_go_negative(): void
    {
        $this->assertFalse(app(Balances::class)->debit($this->member->identity_hash, 'super_likes', 1, 'x'));
        $this->expectException(QueryException::class);
        Balance::query()->create(['identity_hash' => $this->member->identity_hash, 'kind' => 'super_likes', 'amount' => -1]);
    }

    public function test_charge_ids_are_unique_in_the_database(): void
    {
        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'extra_likes_10'));
        $this->expectException(UniqueConstraintViolationException::class);
        Payment::query()->create(Payment::query()->first()->replicate()->forceFill(['public_id' => 'dup'])->toArray() + ['telegram_payment_charge_id' => Payment::query()->first()->telegram_payment_charge_id]);
    }

    public function test_account_deletion_turns_off_renewal_and_keeps_payment_records(): void
    {
        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'premium_monthly'));

        app(AccountDeletionService::class)->delete($this->member);

        $this->assertTrue($this->telegramCalls('editUserStarSubscription')[0][1]['is_canceled']);
        $this->assertFalse(Subscription::query()->first()->auto_renew);
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_pre_checkout_through_the_webhook_is_answered_synchronously(): void
    {
        $this->openShop();
        $order = $this->order($this->member, 'extra_likes_10');
        Queue::fake();

        $this->postJson('/telegram/webhook', ['update_id' => $this->nextUpdateId(), 'pre_checkout_query' => [
            'id' => 'pcq-webhook', 'from' => ['id' => $this->member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'currency' => 'XTR', 'total_amount' => $order->stars, 'invoice_payload' => InvoicePayload::make($order->public_id),
        ]], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret'])->assertOk();

        Queue::assertNothingPushed();
        $this->assertSame([true, null], $this->lastPreCheckoutAnswer());
    }

    public function test_no_second_paid_subscription_while_one_is_running(): void
    {
        $this->openShop();
        $this->pay($this->member, $this->order($this->member, 'premium_monthly'));
        $this->tap($this->member, 'pm:cancel');

        [$status] = app(OrderService::class)->create($this->member, $this->product('premium_monthly'));
        $this->assertSame('already_premium', $status);
    }
}
