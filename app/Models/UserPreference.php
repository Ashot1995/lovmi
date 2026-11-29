<?php

namespace App\Models;

use App\Enums\InterestedIn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserPreference extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'filter_has_bio' => 'boolean',
            'filter_interests' => 'array',
            'filter_languages' => 'array',
            'filter_intentions' => 'array',
            'interested_in' => InterestedIn::class,
            'show_distance' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
