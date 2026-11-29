<?php

namespace App\Monetization;

use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Catalog
{
    /** Product kind → the feature switch that governs it. */
    public const FEATURE_FOR_KIND = [
        'subscription' => 'premium',
        'boost' => 'boost',
        'super_likes' => 'super_like',
        'extra_likes' => 'extra_likes',
    ];

    public function __construct(private readonly Features $features) {}

    /** Products a member can buy right now. */
    public function forSale(string $kind, ?User $user = null): Collection
    {
        if (! $this->features->paymentsOpen() || ! $this->kindOnSale($kind)) {
            return collect();
        }

        return Product::query()->where('kind', $kind)->where('is_active', true)->orderBy('sort')->get()
            ->filter(fn (Product $product) => $product->currentPrice() !== null)->values();
    }

    public function kindOnSale(string $kind): bool
    {
        $feature = self::FEATURE_FOR_KIND[$kind] ?? null;
        if ($feature === null) {
            return false;
        }

        return $feature === 'premium' ? $this->features->isOn('premium') : $this->features->purchasable($feature);
    }

    /** A price change adds a new version; orders already created keep the price they were created with. */
    public function setPrice(Product $product, int $stars, ?int $adminId): ProductPrice
    {
        return DB::transaction(function () use ($product, $stars, $adminId) {
            $before = $product->currentPrice()?->stars;
            $price = ProductPrice::query()->create(['product_id' => $product->id, 'stars' => $stars, 'created_by_id' => $adminId, 'created_at' => now()]);
            app(FinancialAudit::class)->log('price.set', $product, ['code' => $product->code, 'from' => $before, 'to' => $stars], $adminId);

            return $price;
        });
    }
}
