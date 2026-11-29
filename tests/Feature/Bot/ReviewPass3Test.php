<?php

namespace Tests\Feature\Bot;

use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\OrderService;
use App\Monetization\Reconciliation;
use App\Monetization\SubscriptionService;
use App\Telegram\TelegramClient;
use Illuminate\Support\Facades\Http;

/** Regression tests for the findings of review pass 3. */
class ReviewPass3Test extends MonetizationTestCase
{
    public function test_approved_but_unprocessed_checkout_blocks_a_second_subscription(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $a = $this->order($member, 'premium_monthly');
        $this->preCheckout($member, $a);
        $this->assertTrue($this->lastPreCheckoutAnswer()[0]);

        // A's payment is still queued: no new order, and no other order passes checkout.
        [$status] = app(OrderService::class)->create($member, $this->product('premium_monthly'));
        $this->assertSame('already_premium', $status);
    }

    public function test_a_second_subscription_that_slipped_through_never_renews(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $a = $this->order($member, 'premium_monthly');
        $b = $this->order($member, 'premium_monthly');
        $this->pay($member, $a);
        $this->pay($member, $b);

        $this->assertSame(2, Subscription::query()->count());
        $this->assertSame(1, Subscription::query()->where('auto_renew', true)->count());
        $this->assertCount(1, $this->telegramCalls('editUserStarSubscription'));
    }

    public function test_cancel_works_during_the_renewal_grace_period(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $this->pay($member, $this->order($member, 'premium_monthly'));
        Subscription::query()->update(['current_period_end' => now()->subHours(2)]);

        $this->assertSame('ok', app(SubscriptionService::class)->setAutoRenew($member->fresh(), false));
    }

    public function test_paid_subscription_keeps_its_cancel_button_with_longer_complimentary_premium(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $this->pay($member, $this->order($member, 'premium_monthly'));
        $this->premium($member, 60);

        $this->sendText($member, '/premium');
        $buttons = json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup'] ?? '');
        $this->assertStringContainsString('pm:cancel', $buttons);
        $this->assertStringNotContainsString('pm:buy:', $buttons);
    }

    public function test_incomplete_reconciliation_reports_nothing_missing(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $this->pay($member, $this->order($member, 'super_likes_1'));
        $full = array_fill(0, 100, ['id' => 'x', 'amount' => 1, 'date' => time() - 86400 * 10]);
        $this->fakeBotApi(['telegram.test/*/getStarTransactions' => Http::response(['ok' => true, 'result' => ['transactions' => $full]])]);

        $this->assertSame([], app(Reconciliation::class)->run(2)['missing_at_telegram']);
    }

    public function test_refund_of_an_unmatched_charge_leaves_nothing_open(): void
    {
        PaymentEvent::query()->create(['type' => 'payment', 'event_key' => 'pay:um-1', 'telegram_user_id' => 1, 'invoice_payload' => 'x',
            'currency' => 'XTR', 'total_amount' => 10, 'telegram_payment_charge_id' => 'um-1', 'status' => 'unmatched']);
        $this->openShop();
        $member = User::factory()->member()->create();
        $this->refundMessage($member, $this->order($member, 'super_likes_1'), 'um-1');

        $this->assertSame(['processed', 'refunded'], PaymentEvent::query()->orderBy('type')->pluck('status')->sort()->values()->all());
    }

    public function test_file_downloads_use_the_test_environment_path(): void
    {
        config(['telegram.test_environment' => true]);
        $this->fakeBotApi([
            'telegram.test/*/test/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/a.jpg']]),
            'telegram.test/file/*' => Http::response('img'),
        ]);
        app(TelegramClient::class)->downloadFile('file-1');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/test/photos/a.jpg'));
    }
}
