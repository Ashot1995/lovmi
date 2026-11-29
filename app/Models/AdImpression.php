<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int $campaign_id
 * @property int|null $user_id
 * @property Carbon $day
 * @property Carbon|null $clicked_at
 * @property Carbon $created_at
 */
class AdImpression extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['day' => 'date', 'clicked_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
