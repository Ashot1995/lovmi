<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $referrer_id
 * @property int $referred_user_id
 * @property Carbon $link_used_at
 * @property Carbon|null $registered_at
 * @property Carbon|null $profile_completed_at
 * @property Carbon|null $activated_at
 */
class Referral extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'link_used_at' => 'datetime',
            'registered_at' => 'datetime',
            'profile_completed_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }
}
