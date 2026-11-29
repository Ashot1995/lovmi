<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $update_id
 * @property string $type
 * @property string $status
 * @property array<array-key, mixed>|null $payload
 * @property string|null $error
 * @property int $attempts
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 */
class TelegramUpdate extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'update_id';

    protected $guarded = [];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
