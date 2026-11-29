<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $skipper_id
 * @property int $skipped_id
 * @property int $times
 * @property Carbon $skipped_at
 */
class ProfileSkip extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'skipped_at' => 'datetime',
        ];
    }
}
