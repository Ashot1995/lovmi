<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $identity_hash
 * @property Carbon $usage_date
 * @property int $used
 * @property int $quota
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $premium_used
 * @property int $extra_used
 * @property int $super_used
 * @property int $undo_used
 * @property int $profiles_viewed
 */
class DailyLikeUsage extends Model
{
    protected $table = 'daily_like_usage';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'usage_date' => 'date',
        ];
    }
}
