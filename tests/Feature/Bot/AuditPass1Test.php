<?php

namespace Tests\Feature\Bot;

use App\Models\FinancialAuditLog;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Services\LikeService;
use App\Services\LikeResult;
use Illuminate\Support\Facades\Http;

/** Regression tests for the full-project audit, pass 1. */
class AuditPass1Test extends MonetizationTestCase
{
    public function test_purchased_super_likes_stay_usable_when_the_switch_changes(): void
    {
        $member = User::factory()->member(['gender' => 'man'])->create();
        $target = User::factory()->member()->create();
        app(Balances::class)->credit($member->identity_hash, 'super_likes', 2, 'purchase', null, 'test-super');
        app(Features::class)->set('super_like', 'disabled', null);

        $result = app(LikeService::class)->superLike($member, $target);

        $this->assertTrue($result->created());
        $this->assertSame(1, app(Balances::class)->get($member->identity_hash, 'super_likes'));
    }

    public function test_unmatched_payment_whose_refund_arrived_first_is_settled(): void
    {
        $member = User::factory()->member()->create();
        // Refund first (no payment yet), then a payment that matches no order.
        $this->sendUpdate(['update_id' => $this->nextUpdateId(), 'message' => [
            'message_id' => 1, 'date' => time(), 'from' => ['id' => $member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'chat' => ['id' => $member->telegram_id, 'type' => 'private'],
            'refunded_payment' => ['currency' => 'XTR', 'total_amount' => 10, 'invoice_payload' => 'lv1:bogus', 'telegram_payment_charge_id' => 'early-um'],
        ]]);
        $this->sendUpdate(['update_id' => $this->nextUpdateId(), 'message' => [
            'message_id' => 2, 'date' => time(), 'from' => ['id' => $member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'chat' => ['id' => $member->telegram_id, 'type' => 'private'],
            'successful_payment' => ['currency' => 'XTR', 'total_amount' => 10, 'invoice_payload' => 'lv1:bogus', 'telegram_payment_charge_id' => 'early-um'],
        ]]);

        $this->assertSame('refunded', PaymentEvent::query()->where('event_key', 'pay:early-um')->value('status'));
        $this->assertSame('processed', PaymentEvent::query()->where('event_key', 'refund:early-um')->value('status'));
    }

    public function test_open_premium_from_the_console_is_in_the_financial_trail(): void
    {
        config(['app.debug' => false, 'lovmi.monetization.support_contact' => '@lovmi_support']);
        $this->fakeBotApi([
            'telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'is_bot' => true, 'username' => 'Lovmi_bot']]),
            'telegram.test/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '', 'allowed_updates' => ['pre_checkout_query', 'subscription']]]),
        ]);
        $this->artisan('lovmi:payments open-premium --force')->assertSuccessful();

        $this->assertTrue(FinancialAuditLog::query()->where('action', 'product.activate')->exists());
    }
}
