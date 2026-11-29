<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Like;
use App\Models\Report;
use App\Models\User;

/** Builds the member's personal data export. Contains only the member's own data. */
class DataExportService
{
    public function __construct(private readonly MatchService $matches, private readonly ReferralService $referrals) {}

    public function export(User $user): array
    {
        $profile = $user->profile()->with(['photos', 'city'])->first();
        $prefs = $user->preferences()->first();
        $notify = $user->notificationPreferences()->first();
        $iso = fn ($date) => $date?->toIso8601String();

        return [
            'exported_at' => now()->toIso8601String(),
            'service' => 'Lovmi',
            'account' => [
                'telegram_id' => $user->telegram_id,
                'telegram_username' => $user->telegram_username,
                'language' => $user->locale,
                'status' => $user->status->value,
                'created_at' => $iso($user->created_at),
                'registered_at' => $iso($user->registered_at),
                'last_active_at' => $iso($user->last_active_at),
                'referral_code' => $user->referral_code,
                'warnings' => $user->warnings_count,
            ],
            'profile' => $profile ? [
                'display_name' => $profile->display_name,
                'birth_date' => $profile->birth_date?->toDateString(),
                'gender' => $profile->gender?->value,
                'bio' => $profile->bio,
                'country' => $profile->country_code,
                'city' => $profile->cityLabel('en'),
                'approximate_latitude' => $profile->latitude,
                'approximate_longitude' => $profile->longitude,
                'location_source' => $profile->location_source,
                'published_at' => $iso($profile->published_at),
                'moderation_status' => $profile->moderation_status->value,
                'photos' => $profile->photos->map(fn ($photo) => [
                    'position' => $photo->position + 1, 'width' => $photo->width, 'height' => $photo->height, 'added_at' => $iso($photo->created_at),
                ])->all(),
            ] : null,
            'preferences' => $prefs ? [
                'interested_in' => $prefs->interested_in?->value,
                'min_age' => $prefs->min_age,
                'max_age' => $prefs->max_age,
                'max_distance_km' => $prefs->max_distance_km,
                'show_distance' => $prefs->show_distance,
            ] : null,
            'notification_preferences' => $notify?->only(['matches', 'likes', 'messages', 'reminders', 'quiet_start', 'quiet_end', 'timezone']),
            'legal_consents' => $user->legalConsents()->get()->map(fn ($c) => [
                'document' => $c->document, 'version' => $c->version, 'accepted_at' => $iso($c->accepted_at),
            ])->all(),
            // Other members are never identified in an export: counts and dates only.
            'activity' => [
                'likes_sent' => Like::query()->where('liker_id', $user->id)->count(),
                'likes_received' => Like::query()->where('liked_id', $user->id)->count(),
                'active_matches' => $this->matches->activeFor($user)->count(),
                'blocked_accounts' => Block::query()->where('blocker_id', $user->id)->count(),
                'reports_filed' => Report::query()->where('reporter_id', $user->id)->get()->map(fn ($r) => [
                    'category' => $r->category->value, 'status' => $r->status->value, 'description' => $r->description, 'created_at' => $iso($r->created_at),
                ])->all(),
                'referrals' => $this->referrals->stats($user),
            ],
            'moderation' => $user->moderationActions()->where('action', '!=', 'note')->get()->map(fn ($a) => [
                'action' => $a->action->value, 'reason' => $a->reason, 'date' => $iso($a->created_at),
            ])->all(),
            'note' => 'Chat messages are relayed and not stored after delivery. Lovmi cannot export or delete copies that exist in other people\'s Telegram chats.',
        ];
    }
}
