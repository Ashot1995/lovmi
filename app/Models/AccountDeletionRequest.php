<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string|null $identity_hash
 * @property string $status
 * @property Carbon $requested_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $purge_after
 */
class AccountDeletionRequest extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'completed_at' => 'datetime',
            'purge_after' => 'datetime',
        ];
    }
}
