<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['auto_renew' => 'boolean', 'started_at' => 'datetime', 'current_period_end' => 'datetime', 'cancelled_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isCurrent(): bool
    {
        return in_array($this->status, ['active', 'cancelled'], true) && $this->current_period_end->isFuture();
    }
}
