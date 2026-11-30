<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One registration attempt (see the registration tracking migration). No personal data beyond the account id.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $continues_journey_id the restarted or cancelled attempt this one continues
 * @property int|null $root_journey_id the first attempt of that chain (NULL on the first attempt)
 * @property string $source
 * @property string|null $locale
 * @property string|null $country_code
 * @property Carbon $started_at
 * @property Carbon $last_activity_at
 * @property string|null $current_step
 * @property Carbon|null $current_step_presented_at
 * @property int|null $furthest_step_index
 * @property Carbon|null $completed_at
 * @property Carbon|null $ended_at
 * @property string|null $ended_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RegistrationJourney extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'last_activity_at' => 'datetime', 'current_step_presented_at' => 'datetime',
            'completed_at' => 'datetime', 'ended_at' => 'datetime', 'furthest_step_index' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<RegistrationStepVisit, $this> */
    public function visits(): HasMany
    {
        return $this->hasMany(RegistrationStepVisit::class, 'journey_id');
    }

    /** completed, ended, abandoned (inactive longer than the threshold) or ongoing. */
    public function status(int $abandonAfterHours): string
    {
        return match (true) {
            $this->completed_at !== null => 'completed',
            $this->ended_at !== null => 'ended',
            $this->last_activity_at->lt(now()->subHours($abandonAfterHours)) => 'abandoned',
            default => 'ongoing',
        };
    }
}
