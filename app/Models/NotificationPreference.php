<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property bool $matches
 * @property bool $likes
 * @property bool $messages
 * @property bool $reminders
 * @property int|null $quiet_start
 * @property int|null $quiet_end
 * @property string $timezone
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class NotificationPreference extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'matches' => 'boolean',
            'likes' => 'boolean',
            'messages' => 'boolean',
            'reminders' => 'boolean',
        ];
    }

    /** Whether it is now within the member's quiet hours (in their time zone). */
    public function isQuietNow(): bool
    {
        if ($this->quiet_start === null || $this->quiet_end === null) {
            return false;
        }
        try {
            $hour = CarbonImmutable::now($this->timezone)->hour;
        } catch (\Throwable) {
            $hour = CarbonImmutable::now('UTC')->hour;
        }

        return $this->quiet_start < $this->quiet_end
            ? $hour >= $this->quiet_start && $hour < $this->quiet_end
            : $hour >= $this->quiet_start || $hour < $this->quiet_end;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
