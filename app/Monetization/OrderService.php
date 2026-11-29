<?php

namespace App\Monetization;

use App\Models\PaymentOrder;
use App\Services\Eligibility;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class OrderService
{
    public const OK = 'ok';

    public function __construct(private readonly Catalog $catalog, private readonly Membership $membership) {}

    /**
     * Creates an order at the product's current price. Never grants anything: benefits are only
     * granted by PaymentProcessor after Telegram confirms the payment.
     *
     * @return array{0: string, 1: PaymentOrder|null} status ('ok', 'closed', 'unavailable', 'not_allowed', 'already_premium', 'rate_limited', 'not_visible') and order
     */
    public function create(User $user, Product $product): array
    {
        if (! $user->isMember() || $user->identity_hash === null || $user->telegram_id === null) {
            return ['not_allowed', null];
        }
        if (! $product->is_active || ! $this->catalog->kindOnSale($product->kind) || ! app(Features::class)->paymentsOpen()) {
            return ['closed', null];
        }
        // A boost bought while the profile is not shown in search would burn down for nothing.
        if ($product->kind === 'boost' && ! app(Eligibility::class)->isDiscoverable($user->loadMissing('profile'))) {
            return ['not_visible', null];
        }
        $price = $product->currentPrice();
        if ($price === null) {
            return ['unavailable', null];
        }
        // One Stars subscription at a time (even with renewal off: turn renewal back on instead of
        // paying twice). Complimentary Premium may still be upgraded to a paid subscription.
        if ($product->kind === 'subscription' && (app(SubscriptionService::class)->runningStars($user->identity_hash) !== null
            || app(SubscriptionService::class)->pendingStarsCheckout($user->identity_hash))) {
            return ['already_premium', null];
        }
        if (RateLimiter::tooManyAttempts('orders:'.$user->id, 10)) {
            return ['rate_limited', null];
        }
        RateLimiter::hit('orders:'.$user->id, 3600);

        $order = PaymentOrder::query()->create([
            'public_id' => Str::lower(Str::random(20)),
            'user_id' => $user->id,
            'identity_hash' => $user->identity_hash,
            'telegram_user_id' => $user->telegram_id,
            'product_id' => $product->id,
            'price_id' => $price->id,
            'kind' => $product->kind,
            'quantity' => $product->quantity,
            'stars' => $price->stars,
            'status' => 'created',
            'expires_at' => now()->addMinutes(app(\App\Services\Settings::class)->int('orders.ttl_minutes')),
        ]);
        app(FinancialAudit::class)->log('order.create', $order, ['product' => $product->code, 'stars' => $price->stars]);

        return [self::OK, $order];
    }
}
