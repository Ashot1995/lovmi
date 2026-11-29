<?php

namespace App\Filament\Support;

use App\Services\DailyLikeAllowance;
use App\Services\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Dashboard aggregates. A handful of single-pass queries, cached briefly; no member identifiers leave this class. */
class DashboardStats
{
    public const CACHE_KEY = 'lovmi:admin:dashboard';

    public const CACHE_SECONDS = 60;

    /** @return array<string, int|float> */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->compute());
    }

    /** @return array{labels: list<string>, registrations: list<int>, likes: list<int>} */
    public function series(int $days = 14): array
    {
        return Cache::remember(self::CACHE_KEY.':series:'.$days, self::CACHE_SECONDS, function () use ($days): array {
            $from = now()->startOfDay()->subDays($days - 1);
            $perDay = fn (string $table): array => DB::table($table)
                ->where('created_at', '>=', $from)
                ->selectRaw('created_at::date AS day, COUNT(*) AS total')
                ->groupBy('day')->pluck('total', 'day')->all();
            $registrations = $perDay('users');
            $likes = $perDay('likes');

            $labels = $registrationSeries = $likeSeries = [];
            for ($i = 0; $i < $days; $i++) {
                $day = $from->copy()->addDays($i);
                $labels[] = $day->format('M j');
                $registrationSeries[] = (int) ($registrations[$day->toDateString()] ?? 0);
                $likeSeries[] = (int) ($likes[$day->toDateString()] ?? 0);
            }

            return ['labels' => $labels, 'registrations' => $registrationSeries, 'likes' => $likeSeries];
        });
    }

    /** @return array<string, int|float> */
    private function compute(): array
    {
        $now = now();
        $today = $now->copy()->startOfDay();

        $users = DB::table('users')->selectRaw(
            "COUNT(*) FILTER (WHERE status <> 'deleted') AS total,
             COUNT(*) FILTER (WHERE status <> 'deleted' AND registered_at IS NOT NULL) AS registered,
             COUNT(*) FILTER (WHERE status = 'suspended') AS suspended,
             COUNT(*) FILTER (WHERE status = 'banned') AS banned,
             COUNT(*) FILTER (WHERE status IN ('active','hidden') AND last_active_at >= ?) AS dau,
             COUNT(*) FILTER (WHERE status IN ('active','hidden') AND last_active_at >= ?) AS wau,
             COUNT(*) FILTER (WHERE status IN ('active','hidden') AND last_active_at >= ?) AS mau,
             COUNT(*) FILTER (WHERE status <> 'deleted' AND created_at >= ?) AS new_today,
             COUNT(*) FILTER (WHERE status <> 'deleted' AND created_at >= ?) AS new_week",
            [$now->copy()->subDay(), $now->copy()->subDays(7), $now->copy()->subDays(30), $today, $today->copy()->subDays(6)],
        )->first();

        $profiles = DB::table('profiles')->join('users', 'users.id', '=', 'profiles.user_id')->selectRaw(
            "COUNT(*) FILTER (WHERE profiles.is_complete AND users.status <> 'deleted') AS completed,
             COUNT(*) FILTER (WHERE profiles.is_complete AND users.status = 'active') AS active",
        )->first();

        $likes = DB::table('likes')->selectRaw('COUNT(*) AS total, COUNT(*) FILTER (WHERE created_at >= ?) AS today', [$today])->first();
        $matches = DB::table('matches')->selectRaw('COUNT(*) AS total, COUNT(*) FILTER (WHERE created_at >= ?) AS today', [$today])->first();
        $referrals = DB::table('referrals')->selectRaw('COUNT(*) AS total, COUNT(profile_completed_at) AS converted')->first();

        // Same allowance day as the bot uses (configured reset timezone); one row per identity per day.
        $usage = DB::table('daily_like_usage')->where('usage_date', app(DailyLikeAllowance::class)->today())->selectRaw(
            'COUNT(*) FILTER (WHERE used >= 1) AS users,
             COALESCE(AVG(used) FILTER (WHERE used >= 1), 0) AS average,
             COUNT(*) FILTER (WHERE used >= quota) AS exhausted',
        )->first();

        return [
            'users_total' => (int) $users->total,
            'users_registered' => (int) $users->registered,
            'users_suspended' => (int) $users->suspended,
            'users_banned' => (int) $users->banned,
            'dau' => (int) $users->dau,
            'wau' => (int) $users->wau,
            'mau' => (int) $users->mau,
            'new_today' => (int) $users->new_today,
            'new_week' => (int) $users->new_week,
            'profiles_completed' => (int) $profiles->completed,
            'profiles_active' => (int) $profiles->active,
            'likes_total' => (int) $likes->total,
            'likes_today' => (int) $likes->today,
            'matches_total' => (int) $matches->total,
            'matches_today' => (int) $matches->today,
            'reports_open' => (int) DB::table('reports')->whereIn('status', ['pending', 'in_review'])->count(),
            'blocks_total' => (int) DB::table('blocks')->count(),
            'referrals_total' => (int) $referrals->total,
            'referrals_converted' => (int) $referrals->converted,
            'referral_rate' => self::rate((int) $referrals->converted, (int) $referrals->total),
            'registration_rate' => self::rate((int) $users->registered, (int) $users->total),
            'match_rate' => self::rate((int) $matches->total, (int) $likes->total),
            'like_limit' => app(Settings::class)->dailyLikeLimit(),
            'like_users_today' => (int) $usage->users,
            'like_average_today' => round((float) $usage->average, 1),
            'like_exhausted_today' => (int) $usage->exhausted,
        ];
    }

    private static function rate(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }
}
