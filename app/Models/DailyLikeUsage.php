<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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
