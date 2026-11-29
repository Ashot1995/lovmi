<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $type
 * @property string $event_key
 * @property int $telegram_user_id
 * @property string|null $invoice_payload
 * @property string $currency
 * @property int $total_amount
 * @property string|null $telegram_payment_charge_id
 * @property bool $is_recurring
 * @property bool $is_first_recurring
 * @property Carbon|null $subscription_expiration_date
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_recurring' => 'boolean', 'is_first_recurring' => 'boolean', 'subscription_expiration_date' => 'datetime', 'processed_at' => 'datetime'];
    }
}
