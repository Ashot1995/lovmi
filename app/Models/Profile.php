<?php

namespace App\Models;

use App\Enums\Gender;
use App\Enums\ModerationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Profile extends Model
{
    use HasFactory;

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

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
