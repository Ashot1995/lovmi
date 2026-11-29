<?php

namespace App\Models;

use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property int|null $telegram_id
 * @property string|null $identity_hash
 * @property string|null $telegram_username
 * @property string|null $telegram_language_code
 * @property string|null $locale
 * @property UserStatus $status
 * @property Carbon|null $suspended_until
 * @property string|null $restore_status
 * @property Carbon|null $underage_locked_at
 * @property string $referral_code
 * @property int $referral_link_uses
 * @property int $warnings_count
 * @property Carbon|null $bot_blocked_at
 * @property Carbon|null $last_active_at
 * @property Carbon|null $registered_at
 * @property Carbon|null $last_reminded_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $last_skipped_user_id
 * @property Carbon|null $last_skipped_at
 * @property Carbon|null $contact_consent_at
 * @property string|null $contact_method
 * @property Carbon|null $contact_checked_at
 */
class User extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['telegram_id', 'identity_hash', 'telegram_username'];

    protected function casts(): array
    {
        return [
            'last_skipped_at' => 'datetime',
            'contact_consent_at' => 'datetime',
            'contact_checked_at' => 'datetime',
            'telegram_id' => 'integer',
            'status' => UserStatus::class,
            'suspended_until' => 'datetime',
            'underage_locked_at' => 'datetime',
            'bot_blocked_at' => 'datetime',
            'last_active_at' => 'datetime',
            'registered_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** @return HasOne<Profile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    /** @return HasOne<UserPreference, $this> */
    public function preferences(): HasOne
    {
        return $this->hasOne(UserPreference::class);
    }

    /** @return HasOne<NotificationPreference, $this> */
    public function notificationPreferences(): HasOne
    {
        return $this->hasOne(NotificationPreference::class);
    }

    /** @return HasOne<ConversationState, $this> */
    public function conversationState(): HasOne
    {
        return $this->hasOne(ConversationState::class);
    }

    /** @return HasMany<LegalConsent, $this> */
    public function legalConsents(): HasMany
    {
        return $this->hasMany(LegalConsent::class);
    }

    /** @return HasMany<ModerationAction, $this> */
    public function moderationActions(): HasMany
    {
        return $this->hasMany(ModerationAction::class);
    }

    /** @return HasMany<Report, $this> */
    public function reportsAgainst(): HasMany
    {
        return $this->hasMany(Report::class, 'reported_user_id');
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /** Registered member who may use member features (browse requires Active specifically). */
    public function isMember(): bool
    {
        return in_array($this->status, [UserStatus::Active, UserStatus::Hidden], true);
    }

    public function isRestricted(): bool
    {
        return in_array($this->status, [UserStatus::Suspended, UserStatus::Banned], true);
    }

    public function canReceiveMessages(): bool
    {
        return $this->telegram_id !== null && $this->bot_blocked_at === null && $this->status !== UserStatus::Deleted;
    }
}
