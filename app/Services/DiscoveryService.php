<?php

namespace App\Services;

use App\Enums\Gender;
use App\Enums\InterestedIn;
use App\Models\City;
use App\Models\Like;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserPreference;
use App\Monetization\Features;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DiscoveryService
{
    public function __construct(private readonly Eligibility $eligibility, private readonly Settings $settings) {}

    /**
     * Picks the best next candidate for the viewer, or null. One indexed query; the candidate set is
     * filtered and ranked in PostgreSQL and never loaded into PHP.
     *
     * With $publishedAfter only profiles published after that moment are considered (re-engagement: "new
     * connections" is said only when someone new really is there for this member).
     *
     * @return array{profile: Profile, distance_km: float|null}|null
     */
    public function next(User $viewer, ?\DateTimeInterface $publishedAfter = null): ?array
    {
        $profile = $viewer->profile;
        $prefs = $viewer->preferences;

        if (! $viewer->isActive() || ! $profile?->is_complete || ! $prefs?->interested_in || ! $profile->country_code) {
            return null;
        }

        $today = CarbonImmutable::today();
        $weights = config('lovmi.discovery.weights');
        $hasCoordinates = $profile->hasCoordinates();
        $statuses = $this->eligibility->visibleModerationStatuses();
        $genders = Gender::forInterest($prefs->interested_in);
        $accepting = InterestedIn::acceptingGender($profile->gender);

        $distance = $hasCoordinates
            ? 'CASE WHEN p.latitude IS NULL OR p.longitude IS NULL THEN NULL ELSE
                 6371 * 2 * asin(least(1, sqrt(
                   power(sin(radians(p.latitude - :lat) / 2), 2)
                   + cos(radians(:lat2)) * cos(radians(p.latitude)) * power(sin(radians(p.longitude - :lng) / 2), 2)
                 ))) END'
            : 'NULL::float';

        $in = fn (array $values) => implode(',', array_map(fn ($v) => DB::getPdo()->quote($v), $values));

        // Bounding box for the viewer's own distance limit: lets PostgreSQL discard far-away rows
        // before computing distances. Profiles without coordinates are kept (same-city matching).
        $box = '';
        if ($hasCoordinates && $prefs->max_distance_km !== null) {
            $dLat = $prefs->max_distance_km / 111.0;
            $dLng = $prefs->max_distance_km / max(1.0, 111.0 * cos(deg2rad($profile->latitude)));
            $box = sprintf(' AND (p.latitude IS NULL OR (p.latitude BETWEEN %F AND %F AND p.longitude BETWEEN %F AND %F))',
                $profile->latitude - $dLat, $profile->latitude + $dLat, $profile->longitude - $dLng, $profile->longitude + $dLng);
        }

        [$filterSql, $filterBindings] = $this->advancedFilters($viewer, $prefs);
        if ($publishedAfter !== null) {
            $filterSql .= ' AND p.published_at > :published_after';
            $filterBindings['published_after'] = CarbonImmutable::instance($publishedAfter)->toDateTimeString();
        }
        [$prioritySql, $priorityBindings] = $this->priorityTerms();

        // Age from the birth date (older profiles) or the entered age (see Profile::ageSql).
        $age = Profile::ageSql('p', $today->toDateString());
        $sql = "
            SELECT p.id, g.dist AS distance_km
            FROM profiles p
            JOIN users u ON u.id = p.user_id
            JOIN user_preferences cp ON cp.user_id = u.id
            CROSS JOIN LATERAL (SELECT {$distance} AS dist) g
            WHERE u.status = 'active'
              AND u.id <> :me
              -- Matches meet on Telegram: only members with a consented, reachable contact are shown.
              AND u.contact_consent_at IS NOT NULL AND u.contact_method IS NOT NULL
              AND p.is_complete
              AND p.moderation_status IN ({$in($statuses)})
              AND p.country_code = :country
              AND p.gender IN ({$in($genders)})
              AND {$age} BETWEEN :min_age AND :max_age
              AND {$age} >= :adult_age
              AND cp.interested_in IN ({$in($accepting)})
              AND :my_age BETWEEN cp.min_age AND cp.max_age
              AND NOT EXISTS (SELECT 1 FROM likes l WHERE l.liker_id = :me2 AND l.liked_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM matches m WHERE m.user_low_id = least(u.id, :me3::bigint) AND m.user_high_id = greatest(u.id, :me4::bigint))
              AND NOT EXISTS (SELECT 1 FROM blocks b WHERE b.blocker_id = :me5 AND b.blocked_id = u.id)
              AND NOT EXISTS (SELECT 1 FROM blocks b2 WHERE b2.blocker_id = u.id AND b2.blocked_id = :me6){$box}{$filterSql}
              AND NOT EXISTS (SELECT 1 FROM profile_skips s WHERE s.skipper_id = :me7 AND s.skipped_id = u.id AND s.skipped_at > :skip_since)
              AND NOT EXISTS (SELECT 1 FROM reports r WHERE r.reporter_id = :me9 AND r.reported_user_id = u.id)
              AND (
                    (g.dist IS NOT NULL AND g.dist <= COALESCE(:my_max::float, 1e9) AND g.dist <= COALESCE(cp.max_distance_km, 1e9))
                 OR (g.dist IS NULL AND ((:my_max2::float IS NULL AND cp.max_distance_km IS NULL) OR p.city_key = :city_key))
              )
            ORDER BY (
                  :w_prox::float * (CASE WHEN g.dist IS NULL THEN 0.5 ELSE greatest(0, 1 - g.dist / :scale::float) END)
                + :w_act::float * greatest(0, 1 - extract(epoch FROM (now() - COALESCE(u.last_active_at, u.created_at))) / :act_window::float)
                + :w_comp::float * ((CASE WHEN p.bio IS NOT NULL THEN 0.5 ELSE 0 END) + least(p.photos_count, 3) / 6.0)
                + :w_new::float * (CASE WHEN p.published_at > :new_since THEN 1 ELSE 0 END)
                + :w_exp::float * (1.0 / (1 + p.impressions_count / 20.0))
                + :w_liked::float * (CASE WHEN EXISTS (SELECT 1 FROM likes rl WHERE rl.liker_id = u.id AND rl.liked_id = :me8 AND rl.dismissed_at IS NULL) THEN 1 ELSE 0 END)
                + :w_jit::float * random(){$prioritySql}
            ) DESC
            LIMIT 1";

        $bindings = [
            'me' => $viewer->id, 'me2' => $viewer->id, 'me3' => $viewer->id, 'me4' => $viewer->id,
            'me5' => $viewer->id, 'me6' => $viewer->id, 'me7' => $viewer->id, 'me8' => $viewer->id, 'me9' => $viewer->id,
            'country' => $profile->country_code,
            'min_age' => $prefs->min_age,
            'max_age' => $prefs->max_age,
            'adult_age' => (int) config('lovmi.min_age'),
            'my_age' => $profile->age(),
            'skip_since' => now()->subDays($this->settings->int('discovery.skip_cooldown_days'))->toDateTimeString(),
            'my_max' => $prefs->max_distance_km,
            'my_max2' => $prefs->max_distance_km,
            'city_key' => $profile->city_key ?? '',
            'w_prox' => $weights['proximity'], 'w_act' => $weights['activity'], 'w_comp' => $weights['completeness'],
            'w_new' => $weights['new_profile'], 'w_exp' => $weights['exposure'], 'w_liked' => $weights['liked_me'],
            'w_jit' => $weights['jitter'],
            'scale' => max(1, $prefs->max_distance_km ?? 100),
            'act_window' => max(1, (int) config('lovmi.discovery.activity_window_days')) * 86400,
            'new_since' => now()->subDays((int) config('lovmi.discovery.new_profile_days'))->toDateTimeString(),
        ];
        if ($hasCoordinates) {
            $bindings += ['lat' => $profile->latitude, 'lat2' => $profile->latitude, 'lng' => $profile->longitude];
        }
        $bindings += $filterBindings + $priorityBindings;

        $row = DB::selectOne($sql, $bindings);
        if ($row === null) {
            return null;
        }

        $candidate = Profile::query()->with(['photos', 'user.preferences', 'city'])->find($row->id);
        if ($candidate === null) {
            return null;
        }

        return [
            'profile' => $candidate,
            'distance_km' => $this->visibleDistance($viewer, $candidate, $row->distance_km === null ? null : (float) $row->distance_km),
        ];
    }

    /** Distance is shown only when both people allow it. */
    public function visibleDistance(User $viewer, Profile $candidate, ?float $distance): ?float
    {
        if ($distance === null || ! $viewer->preferences?->show_distance || ! $candidate->user?->preferences?->show_distance) {
            return null;
        }
        // A city picked from a list is located at its centre: a distance from it would be invented.
        if ($viewer->profile?->location_source !== 'shared' || $candidate->location_source !== 'shared') {
            return null;
        }

        return $distance;
    }

    /**
     * Advanced filters. Each applies only while its feature switch includes the viewer (free for
     * everyone, or Premium only). A Premium-only filter saved by a member whose Premium ended is kept
     * but ignored, so nothing is lost if they renew.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function advancedFilters(User $viewer, UserPreference $prefs): array
    {
        $features = app(Features::class);
        $on = fn (string $key) => $features->includedFor($key, $viewer);
        $sql = '';
        $bindings = [];

        // A city chosen before moving to another country is ignored (otherwise discovery would stay empty).
        if ($prefs->filter_city_id && $on('filter_city')
            && City::query()->whereKey($prefs->filter_city_id)->value('country_code') === $viewer->profile?->country_code) {
            $sql .= ' AND p.city_id = :f_city';
            $bindings['f_city'] = $prefs->filter_city_id;
        }
        if ($prefs->filter_active_days && $on('filter_recently_active')) {
            $sql .= ' AND u.last_active_at >= :f_active';
            $bindings['f_active'] = now()->subDays($prefs->filter_active_days)->toDateTimeString();
        }
        if (($prefs->filter_intentions ?? []) !== [] && $on('filter_intention')) {
            $sql .= ' AND p.intention = ANY(:f_intentions::text[])';
            $bindings['f_intentions'] = '{'.implode(',', array_map(fn ($v) => '"'.preg_replace('/[^a-z_]/', '', $v).'"', $prefs->filter_intentions)).'}';
        }
        if (($prefs->filter_languages ?? []) !== [] && $on('filter_languages')) {
            $sql .= ' AND jsonb_exists_any(p.languages, :f_languages::text[])';
            $bindings['f_languages'] = '{'.implode(',', array_map(fn ($v) => '"'.preg_replace('/[^a-z]/', '', $v).'"', $prefs->filter_languages)).'}';
        }
        if (($prefs->filter_interests ?? []) !== [] && $on('filter_interests')) {
            $sql .= ' AND jsonb_exists_any(p.interests, :f_interests::text[])';
            $bindings['f_interests'] = '{'.implode(',', array_map(fn ($v) => '"'.preg_replace('/[^a-z_]/', '', $v).'"', $prefs->filter_interests)).'}';
        }
        if (($prefs->filter_min_height || $prefs->filter_max_height) && $on('filter_height')) {
            $sql .= ' AND p.height_cm BETWEEN :f_hmin AND :f_hmax';
            $bindings['f_hmin'] = $prefs->filter_min_height ?? 120;
            $bindings['f_hmax'] = $prefs->filter_max_height ?? 230;
        }
        if ($prefs->filter_has_bio && $on('filter_has_bio')) {
            $sql .= " AND p.bio IS NOT NULL AND p.bio <> ''";
        }
        if ($prefs->filter_min_photos && $on('filter_min_photos')) {
            $sql .= ' AND p.photos_count >= :f_photos';
            // A filter saved when more photos were allowed asks for at most what a profile can now show.
            $bindings['f_photos'] = min((int) $prefs->filter_min_photos, (int) config('lovmi.profile.max_photos'));
        }

        return [$sql, $bindings];
    }

    /**
     * Priority visibility: a bounded bonus for Premium members and a larger temporary one for active
     * boosts. The other terms (proximity, activity, exposure balancing, jitter) still apply, and the
     * exposure term lowers profiles that have been shown a lot, so paid profiles cannot crowd out
     * everyone else.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function priorityTerms(): array
    {
        $features = app(Features::class);
        $settings = $this->settings;
        $sql = '';
        $bindings = [];

        if ($features->mode('priority_visibility') === 'premium' && ($w = $settings->int('priority.premium_weight')) > 0) {
            $grace = now()->subHours((int) config('lovmi.monetization.renewal_grace_hours', 12))->toDateTimeString();
            $sql .= "
                + :w_premium::float * (CASE WHEN EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.identity_hash = u.identity_hash
                    AND ((sub.status IN ('active','cancelled') AND sub.current_period_end > :p_now)
                      OR (sub.status = 'active' AND sub.auto_renew AND sub.source = 'stars' AND sub.current_period_end > :grace))) THEN 1 ELSE 0 END)";
            $bindings += ['w_premium' => $w, 'grace' => $grace, 'p_now' => now()->toDateTimeString()];
        }
        if ($features->isOn('boost') && ($w = $settings->int('priority.boost_weight')) > 0) {
            $sql .= '
                + :w_boost::float * (CASE WHEN EXISTS (SELECT 1 FROM boosts bo WHERE bo.user_id = u.id AND bo.cancelled_at IS NULL
                    AND bo.starts_at <= :b_now AND bo.ends_at > :b_now2) THEN 1 ELSE 0 END)';
            $bindings += ['w_boost' => $w, 'b_now' => now()->toDateTimeString(), 'b_now2' => now()->toDateTimeString()];
        }

        return [$sql, $bindings];
    }

    public function recordImpression(Profile $profile): void
    {
        // Impressions of a boosted profile are counted on the boost (shown to the member and the admin).
        DB::table('boosts')->where('user_id', $profile->user_id)->whereNull('cancelled_at')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->increment('impressions');

        // Query builder, not Eloquent: an impression is not an edit and must not touch updated_at.
        DB::table('profiles')->where('id', $profile->id)->update([
            'impressions_count' => DB::raw('impressions_count + 1'),
            'last_shown_at' => now(),
        ]);
    }

    /** Skipping never touches the like allowance. */
    /** @param  bool  $undoable  only a skip from the discovery card can be undone (not one from a report) */
    public function skip(User $viewer, User $target, bool $undoable = false): void
    {
        if ($viewer->id === $target->id) {
            return;
        }
        if ($undoable) {
            DB::table('users')->where('id', $viewer->id)->update(['last_skipped_user_id' => $target->id, 'last_skipped_at' => now()]);
        }

        DB::statement(
            'INSERT INTO profile_skips (skipper_id, skipped_id, times, skipped_at) VALUES (?, ?, 1, now())
             ON CONFLICT (skipper_id, skipped_id) DO UPDATE SET times = profile_skips.times + 1, skipped_at = now()',
            [$viewer->id, $target->id],
        );
    }

    /**
     * Likes waiting for the viewer's answer, from people who are still available.
     *
     * @return Builder<Like>
     */
    public function receivedLikes(User $viewer): Builder
    {
        $statuses = $this->eligibility->visibleModerationStatuses();

        return Like::query()
            ->where('liked_id', $viewer->id)
            ->whereNull('dismissed_at')
            ->whereHas('liker', fn (Builder $query) => $query->where('status', 'active')->whereNotNull('contact_consent_at')->whereNotNull('contact_method')
                ->whereHas('profile', fn (Builder $q) => $q->where('is_complete', true)->whereIn('moderation_status', $statuses)))
            ->whereRaw('NOT EXISTS (SELECT 1 FROM likes mine WHERE mine.liker_id = ? AND mine.liked_id = likes.liker_id)', [$viewer->id])
            ->whereRaw('NOT EXISTS (SELECT 1 FROM matches m WHERE m.user_low_id = least(likes.liker_id, likes.liked_id) AND m.user_high_id = greatest(likes.liker_id, likes.liked_id))')
            ->whereRaw('NOT EXISTS (SELECT 1 FROM blocks b WHERE (b.blocker_id = likes.liker_id AND b.blocked_id = likes.liked_id) OR (b.blocker_id = likes.liked_id AND b.blocked_id = likes.liker_id))')
            // Someone the viewer reported is never offered to them again (list, count, notifications, l: buttons).
            ->whereRaw('NOT EXISTS (SELECT 1 FROM reports r WHERE r.reporter_id = ? AND r.reported_user_id = likes.liker_id)', [$viewer->id])
            // Super Likes first, then oldest first.
            ->orderByDesc('is_super')->orderBy('created_at')->orderBy('id');
    }

    public function dismissLike(User $viewer, User $liker): void
    {
        Like::query()->where('liker_id', $liker->id)->where('liked_id', $viewer->id)->whereNull('dismissed_at')
            ->update(['dismissed_at' => now()]);
    }
}
