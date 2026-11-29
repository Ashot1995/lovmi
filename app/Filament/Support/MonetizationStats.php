<?php

namespace App\Filament\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Monetisation dashboard aggregates. A few single-pass queries over the financial tables, cached briefly.
 * Only counts and sums leave this class: no member, identity or charge identifier.
 *
 * All periods are UTC (the application timezone): "today" starts at 00:00 UTC, "this month" on the 1st at 00:00 UTC.
 */
class MonetizationStats
{
    public const CACHE_KEY = 'lovmi:admin:monetization';

    public const CACHE_SECONDS = 60;

    /** Telegram's published developer rate per Star on 2026-11-29. Used for a labelled ESTIMATE only, never as income. */
    public const USD_PER_STAR_ESTIMATE = 0.013;

    public const SALE_KINDS = ['subscription', 'boost', 'super_likes', 'extra_likes'];

    /** @return array<string, mixed> */
    public function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->compute());
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, mixed> */
    private function compute(): array
    {
        $now = now('UTC');
        $today = $now->copy()->startOfDay();
        $month = $now->copy()->startOfMonth();
        $periodDays = (int) config('lovmi.monetization.subscription_days', 30);

        // Gross: every Star ever received, including payments that were later refunded.
        $payments = DB::table('payments')->selectRaw(
            "COUNT(*) AS count,
             COUNT(*) FILTER (WHERE paid_at >= ?) AS count_today,
             COUNT(*) FILTER (WHERE paid_at >= ?) AS count_month,
             COALESCE(SUM(stars), 0) AS gross,
             COALESCE(SUM(stars) FILTER (WHERE paid_at >= ?), 0) AS gross_today,
             COALESCE(SUM(stars) FILTER (WHERE paid_at >= ?), 0) AS gross_month,
             COUNT(DISTINCT identity_hash) FILTER (WHERE status = 'paid') AS paying_users,
             COUNT(DISTINCT identity_hash) FILTER (WHERE status = 'paid' AND kind = 'subscription'
                 AND identity_hash IN (SELECT u.identity_hash FROM users u WHERE u.status <> 'deleted')) AS paying_subscribers,
             COUNT(*) FILTER (WHERE kind = 'subscription' AND is_recurring AND NOT is_first_recurring) AS renewals,
             COUNT(*) FILTER (WHERE kind = 'subscription' AND paid_at <= ?) AS ended_periods",
            [$today, $month, $today, $month, $now->copy()->subDays($periodDays)],
        )->first();

        // Refunds are counted on the day they were recorded.
        $refunds = DB::table('refunds')->selectRaw(
            'COUNT(*) AS count,
             COALESCE(SUM(stars), 0) AS stars,
             COALESCE(SUM(stars) FILTER (WHERE created_at >= ?), 0) AS stars_today,
             COALESCE(SUM(stars) FILTER (WHERE created_at >= ?), 0) AS stars_month',
            [$today, $month],
        )->first();

        // Only accounts that still exist: purged rows share an all-zero identity hash.
        $subscriptions = DB::table('subscriptions')->where('identity_hash', '<>', str_repeat('0', 64))
            ->whereIn('identity_hash', DB::table('users')->where('status', '<>', 'deleted')->select('identity_hash'))->selectRaw(
                "COUNT(DISTINCT identity_hash) FILTER (WHERE status IN ('active','cancelled') AND current_period_end > ?) AS active_members,
             COUNT(*) FILTER (WHERE status IN ('active','cancelled') AND current_period_end > ?) AS active,
             COUNT(*) FILTER (WHERE source = 'stars' AND status IN ('active','cancelled') AND current_period_end > ?) AS active_paid,
             COUNT(*) FILTER (WHERE source = 'complimentary' AND status IN ('active','cancelled') AND current_period_end > ?) AS complimentary,
             COUNT(*) FILTER (WHERE status = 'cancelled') AS cancelled,
             COUNT(*) FILTER (WHERE status = 'cancelled' AND current_period_end > ?) AS cancelled_in_period,
             COUNT(*) FILTER (WHERE status = 'expired') AS expired",
                [$now, $now, $now, $now, $now],
            )->first();

        $registered = (int) DB::table('users')->where('status', '<>', 'deleted')->whereNotNull('registered_at')->count();

        $byKind = DB::table('payments')->groupBy('kind')
            ->selectRaw('kind, COUNT(*) AS count, COALESCE(SUM(stars), 0) AS stars, COALESCE(SUM(refunded_stars), 0) AS refunded')
            ->get()->keyBy('kind');
        $sales = [];
        foreach (self::SALE_KINDS as $kind) {
            $row = $byKind->get($kind);
            $sales[$kind] = ['count' => (int) ($row->count ?? 0), 'stars' => (int) ($row->stars ?? 0), 'refunded' => (int) ($row->refunded ?? 0)];
        }

        $ads = DB::table('ad_campaigns')->selectRaw(
            "COUNT(*) FILTER (WHERE status = 'approved' AND (starts_at IS NULL OR starts_at <= ?) AND (ends_at IS NULL OR ends_at > ?)) AS active,
             COUNT(*) FILTER (WHERE status = 'pending') AS pending,
             COALESCE(SUM(impressions_count), 0) AS impressions,
             COALESCE(SUM(clicks_count), 0) AS clicks",
            [$now, $now],
        )->first();

        $gross = (int) $payments->gross;
        $refunded = (int) $refunds->stars;
        $net = $gross - $refunded;

        return [
            'payments_count' => (int) $payments->count,
            'payments_today' => (int) $payments->count_today,
            'payments_month' => (int) $payments->count_month,
            'gross' => $gross,
            'gross_today' => (int) $payments->gross_today,
            'gross_month' => (int) $payments->gross_month,
            'refunds_count' => (int) $refunds->count,
            'refunded' => $refunded,
            'refunded_today' => (int) $refunds->stars_today,
            'refunded_month' => (int) $refunds->stars_month,
            'net' => $net,
            'net_today' => (int) $payments->gross_today - (int) $refunds->stars_today,
            'net_month' => (int) $payments->gross_month - (int) $refunds->stars_month,
            'premium_members' => (int) $subscriptions->active_members,
            'premium_active' => (int) $subscriptions->active,
            'premium_paid' => (int) $subscriptions->active_paid,
            'premium_complimentary' => (int) $subscriptions->complimentary,
            'premium_cancelled' => (int) $subscriptions->cancelled,
            'premium_cancelled_in_period' => (int) $subscriptions->cancelled_in_period,
            'premium_expired' => (int) $subscriptions->expired,
            'paying_users' => (int) $payments->paying_users,
            'paying_subscribers' => (int) $payments->paying_subscribers,
            'registered_members' => $registered,
            'conversion_rate' => self::rate((int) $payments->paying_subscribers, $registered),
            'renewals' => (int) $payments->renewals,
            'ended_periods' => (int) $payments->ended_periods,
            'renewal_rate' => self::rate((int) $payments->renewals, (int) $payments->ended_periods),
            'period_days' => $periodDays,
            'sales' => $sales,
            'ads_active' => (int) $ads->active,
            'ads_pending' => (int) $ads->pending,
            'ads_impressions' => (int) $ads->impressions,
            'ads_clicks' => (int) $ads->clicks,
            'ads_ctr' => self::rate((int) $ads->clicks, (int) $ads->impressions, 2),
            'estimate_usd' => round(max(0, $net) * self::USD_PER_STAR_ESTIMATE, 2),
            'computed_at' => $now->format('Y-m-d H:i').' UTC',
        ];
    }

    public static function rate(int $part, int $whole, int $precision = 1): float
    {
        return $whole > 0 ? round($part / $whole * 100, $precision) : 0.0;
    }
}
