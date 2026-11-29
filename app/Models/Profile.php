<?php

namespace App\Models;

use App\Enums\Gender;
use App\Enums\ModerationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $display_name
 * @property Carbon|null $birth_date
 * @property Gender|null $gender
 * @property string|null $bio
 * @property string|null $country_code
 * @property int|null $city_id
 * @property string|null $city_name
 * @property string|null $city_key
 * @property float|null $latitude
 * @property float|null $longitude
 * @property string|null $location_source
 * @property int $photos_count
 * @property bool $is_complete
 * @property Carbon|null $published_at
 * @property ModerationStatus $moderation_status
 * @property string|null $moderation_note
 * @property string|null $review_requested_at
 * @property Carbon|null $verified_at
 * @property int $impressions_count
 * @property Carbon|null $last_shown_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $height_cm
 * @property string|null $intention
 * @property array<array-key, mixed> $languages
 * @property array<array-key, mixed> $interests
 */
class Profile extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'interests' => 'array',
            'languages' => 'array',
            'birth_date' => 'date',
            'gender' => Gender::class,
            'moderation_status' => ModerationStatus::class,
            'is_complete' => 'boolean',
            'published_at' => 'datetime',
            'verified_at' => 'datetime',
            'last_shown_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<City, $this> */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** @return HasMany<ProfilePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ProfilePhoto::class)->orderBy('position')->orderBy('id');
    }

    public function age(): ?int
    {
        return $this->birth_date?->age;
    }

    public function cityLabel(string $locale): ?string
    {
        return $this->city?->name($locale) ?? $this->city_name;
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}
