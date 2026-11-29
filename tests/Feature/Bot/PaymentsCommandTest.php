<?php

namespace Tests\Feature\Bot;

use App\Models\Product;
use App\Monetization\Catalog;
use App\Monetization\Features;
use Illuminate\Support\Facades\Http;

/** `lovmi:payments`: readiness checks, opening Premium only when every check passes, closing. */
class PaymentsCommandTest extends MonetizationTestCase
{
    private function telegramOk(array $allowed = ['message', 'callback_query', 'pre_checkout_query', 'subscription']): void
    {
        $this->fakeBotApi([
            'telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'is_bot' => true, 'username' => 'Lovmi_bot']]),
            'telegram.test/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '', 'pending_update_count' => 0, 'allowed_updates' => $allowed]]),
        ]);
    }

    public function test_open_premium_refuses_while_a_check_fails(): void
    {
        config(['app.debug' => false, 'lovmi.monetization.support_contact' => null]);
        $this->telegramOk();

        $this->artisan('lovmi:payments open-premium --force')->assertFailed();
        $this->assertFalse(app(Features::class)->paymentsOpen());
        $this->assertFalse((bool) Product::query()->where('code', 'premium_monthly')->value('is_active'));
    }

    public function test_open_premium_refuses_when_payment_updates_are_not_received(): void
    {
        config(['app.debug' => false, 'lovmi.monetization.support_contact' => '@lovmi_support']);
        $this->telegramOk(['message', 'callback_query']);

        $this->artisan('lovmi:payments open-premium --force')->assertFailed();
        $this->assertFalse(app(Features::class)->paymentsOpen());
    }

    public function test_open_premium_puts_only_premium_on_sale_and_close_stops_it(): void
    {
        config(['app.debug' => false, 'lovmi.monetization.support_contact' => '@lovmi_support']);
        $this->telegramOk();

        $this->artisan('lovmi:payments check')->assertSuccessful();
        $this->artisan('lovmi:payments open-premium --force')->assertSuccessful()->expectsOutputToContain('100 Stars per 30 days');

        $catalog = app(Catalog::class);
        $this->assertSame(['premium_monthly'], $catalog->forSale('subscription')->pluck('code')->all());
        $this->assertTrue($catalog->forSale('boost')->isEmpty());
        $this->assertTrue($catalog->forSale('super_likes')->isEmpty());
        $this->assertDatabaseHas('audit_logs', ['action' => 'monetization.open_premium']);

        $this->artisan('lovmi:payments close --force')->assertSuccessful();
        $this->assertTrue($catalog->forSale('subscription')->isEmpty());
    }

    public function test_price_above_the_target_fails_the_check(): void
    {
        config(['app.debug' => false, 'lovmi.monetization.support_contact' => '@lovmi_support']);
        $this->telegramOk();
        app(Catalog::class)->setPrice(Product::query()->where('code', 'premium_monthly')->sole(), 250, null);

        $this->artisan('lovmi:payments check')->assertFailed();
    }
}
