<?php

namespace App\Monetization;

use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Models\User;
use App\Services\DailyLikeAllowance;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lovmi's own sponsored placements. Shown after every N viewed profiles, never to Premium members,
 * only approved campaigns. Targeting uses the viewer's country and city only; advertisers see
 * aggregate impression and click counts, never member data.
 */
class AdService
{
    public function __construct(
        private readonly Features $features,
        private readonly Membership $membership,
        private readonly DailyLikeAllowance $allowance,
        private readonly Settings $settings,
    ) {}

    /** Counts a viewed profile and returns a sponsored placement when one is due. */
    public function afterProfileView(User $viewer): ?array
    {
        // Nothing to count when no sponsored card can be shown (ads off, or a Premium member).
        if ($viewer->identity_hash === null || ! $this->features->isOn('ads') || $this->membership->isPremium($viewer)) {
            return null;
        }
        // One atomic upsert; no explicit row lock shared with the member's likes.
        $viewed = (int) DB::selectOne(
            'INSERT INTO daily_like_usage (identity_hash, usage_date, used, quota, profiles_viewed, created_at, updated_at)
             VALUES (?, ?, 0, ?, 1, now(), now())
             ON CONFLICT (identity_hash, usage_date) DO UPDATE SET profiles_viewed = daily_like_usage.profiles_viewed + 1
             RETURNING profiles_viewed',
            [$viewer->identity_hash, $this->allowance->today(), $this->allowance->limit()],
        )->profiles_viewed;

        if ($viewed % $this->settings->int('ads.interval') !== 0) {
            return null;
        }

        return $this->serve($viewer);
    }

    /** @return array{campaign: AdCampaign, impression: AdImpression}|null */
    public function serve(User $viewer): ?array
    {
        $profile = $viewer->profile;
        $today = now()->toDateString();

        $candidates = AdCampaign::query()
            ->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('country_code')->orWhere('country_code', $profile?->country_code))
            ->where(fn ($q) => $q->whereNull('city_id')->orWhere('city_id', $profile?->city_id))
            ->where(fn ($q) => $q->whereNull('max_impressions')->orWhereColumn('impressions_count', '<', 'max_impressions'))
            ->whereRaw('(SELECT count(*) FROM ad_impressions i WHERE i.campaign_id = ad_campaigns.id AND i.user_id = ? AND i.day = ?) < ad_campaigns.max_per_user_per_day', [$viewer->id, $today])
            ->orderBy('impressions_count')->limit(5)->get();

        foreach ($candidates->shuffle() as $campaign) {
            // Guarded increment: the impression cap holds under concurrency.
            $counted = DB::update('UPDATE ad_campaigns SET impressions_count = impressions_count + 1 WHERE id = ? AND (max_impressions IS NULL OR impressions_count < max_impressions)', [$campaign->id]);
            if ($counted !== 1) {
                continue;
            }
            $impression = AdImpression::query()->create([
                'public_id' => Str::lower(Str::random(12)), 'campaign_id' => $campaign->id, 'user_id' => $viewer->id,
                'day' => $today, 'created_at' => now(),
            ]);

            return ['campaign' => $campaign, 'impression' => $impression];
        }

        return null;
    }

    /** Records the first click of an impression (only the member it was shown to). Returns the URL. */
    public function click(User $viewer, string $impressionPublicId): ?string
    {
        $impression = AdImpression::query()->where('public_id', $impressionPublicId)->where('user_id', $viewer->id)->first();
        // Only a campaign that is approved and running right now: an edited campaign goes back to review
        // (status pending), so old buttons in members' chats never lead to an unreviewed URL.
        $campaign = $impression ? AdCampaign::query()->whereKey($impression->campaign_id)->where('status', 'approved')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->first() : null;
        if ($campaign === null || blank($campaign->url)) {
            return null;
        }
        if ($impression->clicked_at === null
            && AdImpression::query()->whereKey($impression->id)->whereNull('clicked_at')->update(['clicked_at' => now()]) === 1) {
            DB::table('ad_campaigns')->where('id', $campaign->id)->increment('clicks_count');
        }

        return $campaign->url;
    }
}
