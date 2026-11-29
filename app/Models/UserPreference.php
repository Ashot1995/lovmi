<?php

namespace App\Models;

use App\Enums\InterestedIn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property InterestedIn|null $interested_in
 * @property int $min_age
 * @property int $max_age
 * @property int|null $max_distance_km
 * @property bool $show_distance
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $filter_city_id
 * @property int|null $filter_active_days
 * @property array<array-key, mixed> $filter_intentions
 * @property array<array-key, mixed> $filter_languages
 * @property array<array-key, mixed> $filter_interests
 * @property int|null $filter_min_height
 * @property int|null $filter_max_height
 * @property bool $filter_has_bio
 * @property int|null $filter_min_photos
 */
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

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
