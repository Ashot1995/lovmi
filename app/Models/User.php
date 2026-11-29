<?php

namespace App\Models;

use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function preferences(): HasOne
    {
        return $this->hasOne(UserPreference::class);
    }

    public function notificationPreferences(): HasOne
    {
        return $this->hasOne(NotificationPreference::class);
    }

    public function conversationState(): HasOne
    {
        return $this->hasOne(ConversationState::class);
    }

    public function legalConsents(): HasMany
    {
        return $this->hasMany(LegalConsent::class);
    }

    public function moderationActions(): HasMany
    {
        return $this->hasMany(ModerationAction::class);
    }

    public function reportsAgainst(): HasMany
    {
        return $this->hasMany(Report::class, 'reported_user_id');
    }

    public function appeals(): HasMany
    {
        return $this->hasMany(Appeal::class);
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
