<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int|null $order_id
 * @property int|null $user_id
 * @property string|null $identity_hash
 * @property int|null $telegram_user_id
 * @property int|null $product_id
 * @property string $kind
 * @property int $quantity
 * @property string $currency
 * @property int $stars
 * @property string $telegram_payment_charge_id
 * @property bool $is_recurring
 * @property bool $is_first_recurring
 * @property string $status
 * @property int $refunded_stars
 * @property Carbon|null $refunded_at
 * @property Carbon $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Payment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_recurring' => 'boolean', 'is_first_recurring' => 'boolean', 'paid_at' => 'datetime', 'refunded_at' => 'datetime'];
    }

    /** @return BelongsTo<PaymentOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PaymentOrder::class, 'order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasOne<Refund, $this> */
    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class);
    }
}
