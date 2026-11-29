<?php

namespace App\Services;

use App\Enums\ModerationStatus;
use App\Models\User;

class Eligibility
{
    /** Moderation states that may appear in discovery. */
    public function visibleModerationStatuses(): array
    {
        return config('lovmi.moderation.premoderation')
            ? [ModerationStatus::Approved->value]
            : [ModerationStatus::Approved->value, ModerationStatus::Pending->value];
    }

    /** May this member be shown to, and liked by, other people right now? */
    public function isDiscoverable(User $user): bool
    {
        $profile = $user->profile;

        return $user->isActive()
            // Matches talk on Telegram: a member must have a reachable Telegram contact and must
            // have agreed to show it to mutual matches before they can be discovered or matched.
            && $user->contact_consent_at !== null
            && $user->contact_method !== null
            && $profile !== null
            && $profile->is_complete
            && in_array($profile->moderation_status->value, $this->visibleModerationStatuses(), true)
            && $profile->age() !== null
            && $profile->age() >= (int) config('lovmi.min_age');
    }

    /** May this member still be seen by an existing match (hidden members keep their matches)? */
    public function isReachable(User $user): bool
    {
        return $user->isMember() && $user->profile !== null && $user->profile->is_complete;
    }
}
