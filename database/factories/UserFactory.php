<?php

namespace Database\Factories;

use App\Enums\Gender;
use App\Enums\InterestedIn;
use App\Enums\UserStatus;
use App\Models\City;
use App\Models\NotificationPreference;
use App\Models\Profile;
use App\Models\ProfilePhoto;
use App\Models\User;
use App\Models\UserPreference;
use App\Services\IdentityHasher;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Synthetic members for tests and local load tests only. Never used in production.
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        $telegramId = 5_000_000_000 + (++self::$sequence) + random_int(0, 900_000) * 10_000;

        return [
            'public_id' => Str::lower(Str::random(12)),
            'telegram_id' => $telegramId,
            'identity_hash' => app(IdentityHasher::class)->hash($telegramId),
            'telegram_username' => 'test_user_'.self::$sequence,
            'telegram_language_code' => 'en',
            'locale' => 'en',
            'status' => UserStatus::Registering,
            'referral_code' => strtoupper(Str::random(8)),
            'last_active_at' => now(),
        ];
    }

    /**
     * A fully registered, discoverable member in Yerevan.
     *
     * @param  array<string, mixed>  $profile  profile overrides (gender, birth_date, bio, latitude…)
     * @param  array<string, mixed>  $prefs  preference overrides
     */
    public function member(array $profile = [], array $prefs = [], int $photos = 1): static
    {
        return $this->state(['status' => UserStatus::Active, 'registered_at' => now(),
            'contact_consent_at' => now(), 'contact_method' => 'username', 'contact_checked_at' => now()])
            ->afterCreating(function (User $user) use ($profile, $prefs, $photos) {
                $city = City::query()->where('name_en', 'Yerevan')->first();

                $created = Profile::query()->create(array_merge([
                    'user_id' => $user->id,
                    'display_name' => 'Tester'.chr(65 + $user->id % 26),
                    // Entered age (registration since 2026-11-29). Pass 'birth_date' to model an older profile.
                    'age_years' => 25,
                    'age_set_on' => now()->toDateString(),
                    'gender' => Gender::Woman,
                    'bio' => 'Synthetic test profile.',
                    'country_code' => 'AM',
                    'city_id' => $city?->id,
                    'city_key' => $city ? 'id:'.$city->id : null,
                    'latitude' => 40.18,
                    'longitude' => 44.51,
                    'location_source' => 'manual',
                    'photos_count' => max(1, $photos),
                    'is_complete' => true,
                    'published_at' => now(),
                    'moderation_status' => 'approved',
                ], $profile));

                for ($i = 0; $i < max(1, $photos); $i++) {
                    ProfilePhoto::query()->create([
                        'profile_id' => $created->id,
                        'telegram_file_id' => 'file-'.$user->id.'-'.$i,
                        'telegram_file_unique_id' => 'uniq-'.$user->id.'-'.$i,
                        'position' => $i,
                        'width' => 800,
                        'height' => 1000,
                        'file_size' => 120_000,
                    ]);
                }

                UserPreference::query()->create(array_merge([
                    'user_id' => $user->id,
                    'interested_in' => InterestedIn::Everyone,
                    'min_age' => 18,
                    'max_age' => 100,
                    'max_distance_km' => null,
                    'show_distance' => true,
                ], $prefs));

                NotificationPreference::query()->create(['user_id' => $user->id]);

                foreach (['terms', 'privacy', 'age_18'] as $document) {
                    $user->legalConsents()->create(['document' => $document, 'version' => '2026-11-28', 'accepted_at' => now()]);
                }
            });
    }
}
