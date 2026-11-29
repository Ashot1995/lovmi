<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $identity_hash
 * @property int|null $product_id
 * @property string $source
 * @property string $status
 * @property string|null $telegram_payment_charge_id
 * @property bool $auto_renew
 * @property Carbon $started_at
 * @property Carbon $current_period_end
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $ended_at
 * @property int|null $granted_by_id
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Subscription extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['auto_renew' => 'boolean', 'started_at' => 'datetime', 'current_period_end' => 'datetime', 'cancelled_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
