<?php

namespace Tests\Feature\Admin;

use App\Models\AdCampaign;
use App\Models\Payment;
use App\Models\PaymentOrder;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Str;

/** Seeds monetisation rows directly (the catalogue, prices and feature flags come from the migrations). */
abstract class MonetizationTestCase extends AdminTestCase
{
    protected function product(string $code): Product
    {
        return Product::query()->where('code', $code)->firstOrFail();
    }

    protected function order(User $user, Product $product, array $attributes = []): PaymentOrder
    {
        $price = $product->currentPrice();

        return PaymentOrder::query()->create($attributes + [
            'public_id' => 'ord'.Str::lower(Str::random(16)), 'user_id' => $user->id, 'identity_hash' => $user->identity_hash,
            'telegram_user_id' => $user->telegram_id, 'product_id' => $product->id, 'price_id' => $price->id,
            'kind' => $product->kind, 'quantity' => $product->quantity, 'stars' => $price->stars,
            'status' => 'created', 'expires_at' => now()->addHour(),
        ]);
    }

    protected function payment(User $user, string $code, array $attributes = []): Payment
    {
        $product = $this->product($code);
        $order = $this->order($user, $product, ['status' => 'paid', 'paid_at' => now()]);

        return Payment::query()->create($attributes + [
            'public_id' => 'pay'.Str::lower(Str::random(16)), 'order_id' => $order->id, 'user_id' => $user->id,
            'identity_hash' => $user->identity_hash, 'telegram_user_id' => $user->telegram_id, 'product_id' => $product->id,
            'kind' => $product->kind, 'quantity' => $product->quantity, 'currency' => 'XTR', 'stars' => $order->stars,
            'telegram_payment_charge_id' => 'charge-'.Str::random(20), 'status' => 'paid', 'paid_at' => now(),
        ]);
    }

    protected function subscription(User $user, array $attributes = []): Subscription
    {
        return Subscription::query()->create($attributes + [
            'user_id' => $user->id, 'identity_hash' => $user->identity_hash, 'source' => 'complimentary', 'status' => 'active',
            'auto_renew' => false, 'started_at' => now()->subDay(), 'current_period_end' => now()->addDays(10),
        ]);
    }

    protected function campaign(array $attributes = []): AdCampaign
    {
        return AdCampaign::query()->create($attributes + [
            'name' => 'Spring campaign', 'status' => 'draft', 'kind' => 'text', 'text' => 'Visit our partner',
            'button_label' => 'Open', 'url' => 'https://example.com/offer', 'max_per_user_per_day' => 1,
        ]);
    }
}
