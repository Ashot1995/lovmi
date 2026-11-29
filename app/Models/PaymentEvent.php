<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_recurring' => 'boolean', 'is_first_recurring' => 'boolean', 'subscription_expiration_date' => 'datetime', 'processed_at' => 'datetime'];
    }
}
