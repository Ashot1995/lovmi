<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Like;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Balances;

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
                'age' => $profile->age(),
                'age_entered' => $profile->age_years,
                'age_entered_on' => $profile->age_set_on?->toDateString(),
                // Only for profiles created before ages were entered as a number.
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
                'intention' => $profile->intention,
                'height_cm' => $profile->height_cm,
                'languages' => $profile->languages,
                'interests' => $profile->interests,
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
                // Advanced filters (all filter_* columns).
                'filters' => collect($prefs->getAttributes())->filter(fn ($v, string $k): bool => str_starts_with($k, 'filter_'))->all(),
            ] : null,
            'notification_preferences' => $notify?->only(['matches', 'likes', 'reminders', 'quiet_start', 'quiet_end', 'timezone']),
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
            'purchases' => Payment::query()->where('identity_hash', $user->identity_hash)->orderBy('id')->get()->map(fn ($p) => [
                'reference' => $p->public_id, 'item' => $p->product?->code, 'stars' => $p->stars, 'status' => $p->status,
                'paid_at' => $iso($p->paid_at), 'refunded_at' => $iso($p->refunded_at),
            ])->all(),
            'premium' => Subscription::query()->where('identity_hash', $user->identity_hash)->orderBy('id')->get()->map(fn ($s) => [
                'source' => $s->source, 'status' => $s->status, 'started_at' => $iso($s->started_at), 'period_end' => $iso($s->current_period_end), 'auto_renew' => $s->auto_renew,
            ])->all(),
            'balances' => collect(Balances::KINDS)->mapWithKeys(fn ($k) => [$k => app(Balances::class)->get($user->identity_hash, $k)])->all(),
            'telegram_contact' => [
                'consented_at' => $iso($user->contact_consent_at),
                'shared_as' => $user->contact_method,
            ],
            'note' => 'Lovmi does not relay or store conversations: matches talk directly on Telegram. Lovmi cannot export or delete messages held in Telegram chats.',
        ];
    }
}
