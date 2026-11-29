<?php

namespace App\Services;

use App\Enums\Gender;
use App\Enums\InterestedIn;
use App\Enums\ModerationStatus;
use App\Enums\UserStatus;
use App\Models\City;
use App\Models\NotificationPreference;
use App\Models\Profile;
use App\Models\ProfilePhoto;
use App\Models\User;
use App\Models\UserPreference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProfileService
{
    public const BIRTH_OK = 'ok';
    public const BIRTH_INVALID = 'invalid';
    public const BIRTH_UNDERAGE = 'underage';

    public function __construct(
        private readonly GeoService $geo,
        private readonly ReferralService $referrals,
        private readonly Metrics $metrics,
    ) {}

    /** Creates the draft rows registration writes into. Safe to call repeatedly. */
    public function ensureDraft(User $user): Profile
    {
        UserPreference::query()->firstOrCreate(['user_id' => $user->id]);
        NotificationPreference::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['timezone' => config('lovmi.notifications.default_timezone')],
        );

        return Profile::query()->firstOrCreate(['user_id' => $user->id]);
    }

    public function discardDraft(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->profile()->delete();
            $user->preferences()->delete();
            $user->conversationState()->delete();
        });
        $user->unsetRelations();
    }

    /** Parses DD.MM.YYYY (also / or - separators). Returns null when it is not a real calendar date. */
    public function parseBirthDate(string $input): ?CarbonImmutable
    {
        if (! preg_match('~^\s*(\d{1,2})[./\-\s](\d{1,2})[./\-\s](\d{4})\s*$~', $input, $m)) {
            return null;
        }
        [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day, 0, 0, 0, 'UTC');
    }

    public function classifyBirthDate(?CarbonImmutable $date): string
    {
        if ($date === null || $date->isFuture()) {
            return self::BIRTH_INVALID;
        }
        // Whole years (Carbon 3 returns a fraction): 99 years and some days is still 99.
        $age = (int) floor($date->diffInYears(CarbonImmutable::today('UTC')));
        if ($age > (int) config('lovmi.max_age')) {
            return self::BIRTH_INVALID;
        }

        return $age < (int) config('lovmi.min_age') ? self::BIRTH_UNDERAGE : self::BIRTH_OK;
    }

    /** Members cannot change a birth date once the profile is published. */
    public function setBirthDate(Profile $profile, CarbonImmutable $date): bool
    {
        if ($profile->is_complete || $this->classifyBirthDate($date) !== self::BIRTH_OK) {
            return false;
        }
        $profile->update(['birth_date' => $date->toDateString()]);

        return true;
    }

    /** Locks the account out of registration after an under-18 declaration. */
    public function lockUnderage(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->discardDraft($user);
            // Only the lock is written: the status is left as it is (a ban committed meanwhile stays).
            User::query()->whereKey($user->id)->update(['underage_locked_at' => now(), 'updated_at' => now()]);
        });
        $user->refresh();
        $this->metrics->increment('underage_rejections');
    }

    public function setName(Profile $profile, string $name): void
    {
        $this->editLocked($profile, fn (Profile $locked) => ['display_name' => $name]);
    }

    public function setBio(Profile $profile, ?string $bio): void
    {
        $this->editLocked($profile, fn (Profile $locked) => ['bio' => $bio === '' ? null : $bio]);
    }

    /**
     * Optional attributes (intention, height, languages, interests). Validated against fixed
     * catalogues; they are not public free text, so they do not send the profile back to review.
     */
    public function setDetails(Profile $profile, array $changes): void
    {
        $clean = [];
        if (array_key_exists('intention', $changes)) {
            $clean['intention'] = in_array($changes['intention'], \App\Support\ProfileAttributes::INTENTIONS, true) ? $changes['intention'] : null;
        }
        if (array_key_exists('height_cm', $changes)) {
            $h = $changes['height_cm'];
            $clean['height_cm'] = is_int($h) && $h >= \App\Support\ProfileAttributes::HEIGHT_MIN && $h <= \App\Support\ProfileAttributes::HEIGHT_MAX ? $h : null;
        }
        if (array_key_exists('languages', $changes)) {
            $clean['languages'] = \App\Support\ProfileAttributes::clean((array) $changes['languages'], \App\Support\ProfileAttributes::LANGUAGES);
        }
        if (array_key_exists('interests', $changes)) {
            $clean['interests'] = \App\Support\ProfileAttributes::clean((array) $changes['interests'], \App\Support\ProfileAttributes::INTERESTS, \App\Support\ProfileAttributes::MAX_INTERESTS);
        }
        if ($clean !== []) {
            DB::transaction(fn () => Profile::query()->lockForUpdate()->findOrFail($profile->id)->update($clean));
            $profile->refresh();
        }
    }

    /** Re-reads the profile under lock, so a moderation decision taken meanwhile is not overwritten. */
    private function editLocked(Profile $profile, callable $changes): void
    {
        DB::transaction(function () use ($profile, $changes) {
            $locked = Profile::query()->lockForUpdate()->findOrFail($profile->id);
            $locked->update($changes($locked) + $this->reviewAgain($locked));
        });
        $profile->refresh();
    }

    public function setGender(Profile $profile, Gender $gender): void
    {
        $profile->update(['gender' => $gender]);
    }

    public function setInterest(User $user, InterestedIn $interest): void
    {
        $prefs = UserPreference::query()->firstOrCreate(['user_id' => $user->id]);
        $changes = ['interested_in' => $interest];

        // First answer: start with a sensible age window around the member's own age.
        if ($prefs->interested_in === null && ($age = $user->profile?->age())) {
            $spread = (int) config('lovmi.discovery.default_age_spread');
            $changes += [
                'min_age' => max((int) config('lovmi.min_age'), $age - $spread),
                'max_age' => min((int) config('lovmi.max_age'), $age + $spread),
                'max_distance_km' => (int) config('lovmi.discovery.default_distance_km'),
            ];
        }
        $prefs->update($changes);
    }

    /**
     * Stores a shared location, rounded. When no known city is near, nothing is stored and false is
     * returned: the member then picks a country and city, so coordinates and city never disagree.
     */
    public function setSharedLocation(Profile $profile, float $latitude, float $longitude): bool
    {
        $latitude = $this->geo->coarse($latitude);
        $longitude = $this->geo->coarse($longitude);
        $city = $this->geo->nearestCity($latitude, $longitude);
        if ($city === null) {
            return false;
        }

        $profile->update([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_source' => 'shared',
            'city_id' => $city->id,
            'city_name' => null,
            'country_code' => $city->country_code,
            'city_key' => $this->geo->cityKey($city, null, null),
        ]);

        return true;
    }

    public function setCity(Profile $profile, City $city): void
    {
        $profile->update([
            'city_id' => $city->id,
            'city_name' => null,
            'country_code' => $city->country_code,
            'city_key' => $this->geo->cityKey($city, null, null),
            // A chosen city is located at its centre.
            'latitude' => $city->latitude,
            'longitude' => $city->longitude,
            'location_source' => 'manual',
        ]);
    }

    public function setManualCity(Profile $profile, string $countryCode, string $cityName): void
    {
        // An unknown city has no coordinates; it matches people in the same city or with no distance limit.
        $profile->update([
            'city_id' => null,
            'city_name' => $cityName,
            'country_code' => $countryCode,
            'city_key' => $this->geo->cityKey(null, $countryCode, $cityName),
            'latitude' => null,
            'longitude' => null,
            'location_source' => 'manual',
        ]);
    }

    /**
     * Validates a Telegram photo message and stores the largest size's file id.
     *
     * @param  array<int, array<string, mixed>>  $sizes  Telegram PhotoSize list
     * @return string 'added' | 'limit' | 'invalid' | 'too_small' | 'too_large' | 'duplicate'
     */
    public function addPhoto(Profile $profile, array $sizes, ?int $replacePosition = null): string
    {
        $photo = $this->largestPhoto($sizes);
        if ($photo === null) {
            return 'invalid';
        }
        if (min($photo['width'], $photo['height']) < (int) config('lovmi.profile.photo_min_side')) {
            return 'too_small';
        }
        if (($photo['file_size'] ?? 0) > (int) config('lovmi.profile.photo_max_bytes')) {
            return 'too_large';
        }

        try {
            return DB::transaction(function () use ($profile, $photo, $replacePosition) {
                $profile = Profile::query()->lockForUpdate()->findOrFail($profile->id);
                $photos = $profile->photos()->get();

                if ($photos->contains('telegram_file_unique_id', $photo['file_unique_id'])) {
                    return 'duplicate';
                }

                $attributes = [
                    'telegram_file_id' => $photo['file_id'],
                    'telegram_file_unique_id' => $photo['file_unique_id'],
                    'width' => $photo['width'],
                    'height' => $photo['height'],
                    'file_size' => $photo['file_size'] ?? null,
                ];

                if ($replacePosition !== null && ($existing = $photos->values()->get($replacePosition))) {
                    $existing->update($attributes);
                } else {
                    if ($photos->count() >= (int) config('lovmi.profile.max_photos')) {
                        return 'limit';
                    }
                    $profile->photos()->create($attributes + ['position' => $photos->count()]);
                }

                $this->syncPhotos($profile);

                return 'added';
            });
        } catch (Throwable $e) {
            report($e);

            return 'invalid';
        }
    }

    /** Returns false when the last photo of a published profile would be removed. */
    public function removePhoto(Profile $profile, int $index): bool
    {
        return DB::transaction(function () use ($profile, $index) {
            $profile = Profile::query()->lockForUpdate()->findOrFail($profile->id);
            $photos = $profile->photos()->get()->values();
            $photo = $photos->get($index);
            if ($photo === null || ($profile->is_complete && $photos->count() <= 1)) {
                return false;
            }
            $photo->delete();
            $this->syncPhotos($profile);

            return true;
        });
    }

    /** Moves the photo at $index to $newIndex (0 = main photo). */
    public function movePhoto(Profile $profile, int $index, int $newIndex): bool
    {
        return DB::transaction(function () use ($profile, $index, $newIndex) {
            $profile = Profile::query()->lockForUpdate()->findOrFail($profile->id);
            $photos = $profile->photos()->get()->values();
            if (! $photos->has($index) || ! $photos->has($newIndex) || $index === $newIndex) {
                return false;
            }
            $moved = $photos->pull($index);
            $ordered = $photos->values();
            $ordered->splice($newIndex, 0, [$moved]);
            foreach ($ordered->values() as $position => $photo) {
                ProfilePhoto::query()->whereKey($photo->id)->update(['position' => $position]);
            }
            if ($newIndex === 0 || $index === 0) {
                $profile->update($this->reviewAgain($profile));
            }

            return true;
        });
    }

    /** @return list<string> missing requirement keys */
    public function missingRequirements(User $user): array
    {
        $profile = $user->profile()->first();
        $prefs = $user->preferences()->first();
        $missing = [];

        foreach (['display_name' => 'name', 'birth_date' => 'birth_date', 'gender' => 'gender', 'country_code' => 'location'] as $column => $key) {
            if (blank($profile?->{$column})) {
                $missing[] = $key;
            }
        }
        if (blank($prefs?->interested_in)) {
            $missing[] = 'interest';
        }
        if (($profile?->photos()->count() ?? 0) < 1) {
            $missing[] = 'photos';
        }
        // Matches meet on Telegram: a reachable contact and consent to share it are required.
        if ($user->contact_consent_at === null || $user->contact_method === null) {
            $missing[] = 'contact';
        }

        return $missing;
    }

    /** Activates the profile. Only possible when every mandatory field is present and the member is an adult. */
    public function publish(User $user): bool
    {
        if ($user->underage_locked_at !== null || $user->status !== UserStatus::Registering || $this->missingRequirements($user) !== []) {
            return false;
        }
        if ($this->classifyBirthDate(CarbonImmutable::parse($user->profile()->value('birth_date'))) !== self::BIRTH_OK) {
            return false;
        }
        if ($user->legalConsents()->whereIn('document', ['terms', 'privacy', 'age_18'])->distinct()->count('document') < 3) {
            return false;
        }

        $published = DB::transaction(function () use ($user) {
            // Re-checked under the lock: a double tap on "publish" publishes once.
            $locked = User::query()->lock('for no key update')->findOrFail($user->id);
            if ($locked->status !== UserStatus::Registering || $locked->underage_locked_at !== null) {
                return false;
            }
            $profile = Profile::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $this->syncPhotos($profile);
            $profile->update(['is_complete' => true, 'published_at' => now(), 'moderation_status' => ModerationStatus::Pending, 'review_requested_at' => now()]);
            $locked->forceFill(['status' => UserStatus::Active, 'registered_at' => $locked->registered_at ?? now()])->save();
            $locked->conversationState()->delete();
            $this->referrals->markProfileCompleted($locked);
            // Re-registering must not escape an automatic hold: open reports carried over from the
            // previous account of the same person are counted again.
            app(ReportService::class)->holdIfHeavilyReported($locked);

            return true;
        });
        $user->refresh();
        $user->unsetRelations();
        if ($published) {
            $this->metrics->increment('registrations_completed');
        }

        return $published;
    }

    /** Conditional updates: a ban or suspension committed meanwhile is never overwritten. */
    public function hide(User $user): void
    {
        User::query()->whereKey($user->id)->where('status', UserStatus::Active)->update(['status' => UserStatus::Hidden, 'updated_at' => now()]);
        $user->refresh();
    }

    public function show(User $user): void
    {
        User::query()->whereKey($user->id)->where('status', UserStatus::Hidden)->update(['status' => UserStatus::Active, 'updated_at' => now()]);
        $user->refresh();
    }

    private function syncPhotos(Profile $profile): void
    {
        $photos = $profile->photos()->get()->values();
        foreach ($photos as $position => $photo) {
            if ($photo->position !== $position) {
                ProfilePhoto::query()->whereKey($photo->id)->update(['position' => $position]);
            }
        }
        $profile->update(['photos_count' => $photos->count()] + $this->reviewAgain($profile));
    }

    /** Edited public content of a reviewed profile goes back to the review queue. */
    private function reviewAgain(Profile $profile): array
    {
        if (! $profile->is_complete) {
            return [];
        }

        return match ($profile->moderation_status) {
            // An approved profile stays visible while the edit waits for review.
            ModerationStatus::Approved => ['moderation_status' => ModerationStatus::Pending, 'review_requested_at' => now()],
            // A rejected profile stays hidden until a moderator approves the new version.
            ModerationStatus::Rejected => ['moderation_status' => ModerationStatus::Resubmitted, 'review_requested_at' => now()],
            // A hold after reports is about the person, not the edit: it stays held, at the top of the queue.
            default => [],
        };
    }

    /** @param  array<int, mixed>  $sizes */
    private function largestPhoto(array $sizes): ?array
    {
        $best = null;
        foreach ($sizes as $size) {
            if (! is_array($size)
                || ! is_string($size['file_id'] ?? null) || $size['file_id'] === '' || strlen($size['file_id']) > 512
                || ! is_string($size['file_unique_id'] ?? null) || strlen($size['file_unique_id']) > 64
                || ! is_int($size['width'] ?? null) || ! is_int($size['height'] ?? null)) {
                continue;
            }
            if ($best === null || $size['width'] * $size['height'] > $best['width'] * $best['height']) {
                $best = $size;
            }
        }

        return $best;
    }
}
