<?php

namespace Tests\Feature\Bot;

use App\Models\PaymentOrder;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Features;
use App\Monetization\InvoicePayload;
use App\Monetization\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Helpers for monetisation tests. Telegram is always faked; no real Stars are ever involved.
 */
abstract class MonetizationTestCase extends TestCase
{
    use RefreshDatabase;

    private static int $chargeSeq = 1;

    private static int $updateSeq = 900000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBotApi();
    }

    protected function fakeBotApi(array $overrides = []): void
    {
        $this->fakeTelegram($overrides + [
            'telegram.test/*/createInvoiceLink' => Http::response(['ok' => true, 'result' => 'https://t.me/$test-invoice-link']),
            'telegram.test/*/getStarTransactions' => Http::response(['ok' => true, 'result' => ['transactions' => []]]),
        ]);
    }

    /** Opens purchases (payments master switch, Premium on sale) and activates every product. */
    protected function openShop(): void
    {
        $features = app(Features::class);
        $features->set('payments', 'enabled', null);
        $features->set('premium', 'enabled', null);
        Product::query()->update(['is_active' => true]);
    }

    protected function product(string $code): Product
    {
        return Product::query()->where('code', $code)->firstOrFail();
    }

    protected function order(User $user, string $code): PaymentOrder
    {
        [$status, $order] = app(OrderService::class)->create($user, $this->product($code));
        $this->assertSame(OrderService::OK, $status, 'order creation failed: '.$status);

        return $order;
    }

    protected function premium(User $user, int $days = 30): Subscription
    {
        return Subscription::query()->create([
            'user_id' => $user->id, 'identity_hash' => $user->identity_hash, 'source' => 'complimentary', 'status' => 'active',
            'auto_renew' => false, 'started_at' => now(), 'current_period_end' => now()->addDays($days),
        ]);
    }

    protected function preCheckout(User $user, PaymentOrder $order, array $overrides = []): string
    {
        return $this->sendUpdate(['update_id' => ++self::$updateSeq, 'pre_checkout_query' => $overrides + [
            'id' => 'pcq'.self::$updateSeq, 'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'currency' => 'XTR', 'total_amount' => $order->stars, 'invoice_payload' => InvoicePayload::make($order->public_id),
        ]]);
    }

    /** Last answerPreCheckoutQuery call: [ok, error_message]. */
    protected function lastPreCheckoutAnswer(): array
    {
        $call = collect($this->telegramCalls('answerPreCheckoutQuery'))->last();

        return [$call[1]['ok'] ?? null, $call[1]['error_message'] ?? null];
    }

    /** Simulates Telegram's successful_payment service message. */
    protected function pay(User $user, PaymentOrder $order, array $overrides = []): string
    {
        $payment = $overrides + [
            'currency' => 'XTR',
            'total_amount' => $order->stars,
            'invoice_payload' => InvoicePayload::make($order->public_id),
            'telegram_payment_charge_id' => 'charge-'.(self::$chargeSeq++),
        ];
        if ($order->kind === 'subscription' && ! array_key_exists('is_recurring', $overrides)) {
            $payment += ['is_recurring' => true, 'is_first_recurring' => true, 'subscription_expiration_date' => now()->addDays(30)->getTimestamp()];
        }

        $this->sendUpdate(['update_id' => ++self::$updateSeq, 'message' => [
            'message_id' => self::$updateSeq, 'date' => time(),
            'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'chat' => ['id' => $user->telegram_id, 'type' => 'private'],
            'successful_payment' => $payment,
        ]]);

        return $payment['telegram_payment_charge_id'];
    }

    protected function refundMessage(User $user, PaymentOrder $order, string $charge): void
    {
        $this->sendUpdate(['update_id' => ++self::$updateSeq, 'message' => [
            'message_id' => self::$updateSeq, 'date' => time(),
            'from' => ['id' => $user->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'chat' => ['id' => $user->telegram_id, 'type' => 'private'],
            'refunded_payment' => ['currency' => 'XTR', 'total_amount' => $order->stars, 'invoice_payload' => InvoicePayload::make($order->public_id), 'telegram_payment_charge_id' => $charge],
        ]]);
    }

    protected function nextUpdateId(): int
    {
        return ++self::$updateSeq;
    }
}
