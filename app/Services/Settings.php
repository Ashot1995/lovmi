<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;

/** Admin-editable overrides stored in app_settings, falling back to config/lovmi.php. */
class Settings
{
    /** key => [config path, min, max] — the only keys that may be overridden at runtime. */
    public const EDITABLE = [
        // The free release promises everyone the same 20 likes: it can be lowered, never raised above 20.
        'likes.daily_limit' => ['lovmi.likes.daily_limit', 1, 20],
        'discovery.skip_cooldown_days' => ['lovmi.discovery.skip_cooldown_days', 0, 365],
        // At least two independent reporters, so one account cannot hide someone.
        'moderation.auto_hide_reports' => ['lovmi.moderation.auto_hide_reports', 2, 100],
        // Monetisation allowances and tuning (all editable in the admin panel).
        'premium.daily_super_likes' => ['lovmi.monetization.premium_daily_super_likes', 0, 50],
        'premium.monthly_boost_credits' => ['lovmi.monetization.premium_monthly_boost_credits', 0, 10],
        'premium.daily_like_safety_cap' => ['lovmi.monetization.premium_daily_like_safety_cap', 50, 5000],
        'boost.credit_minutes' => ['lovmi.monetization.boost_credit_minutes', 10, 1440],
        'undo.daily_limit' => ['lovmi.monetization.undo_daily_limit', 1, 1000],
        'undo.window_minutes' => ['lovmi.monetization.undo_window_minutes', 1, 1440],
        'priority.premium_weight' => ['lovmi.monetization.priority_premium_weight', 0, 100],
        'priority.boost_weight' => ['lovmi.monetization.priority_boost_weight', 0, 200],
        'ads.interval' => ['lovmi.monetization.ads_interval', 3, 1000],
        'orders.ttl_minutes' => ['lovmi.monetization.order_ttl_minutes', 5, 1440],
        // Registration funnel: a registration without any activity for this long counts as abandoned.
        'registration.abandon_after_hours' => ['lovmi.registration.abandon_after_hours', 1, 720], // ≤ 30-day prune of unfinished registrations
        // Re-engagement: minimum days between two automatic messages to one member.
        'reengagement.min_interval_days' => ['lovmi.notifications.reengagement_min_interval_days', 1, 30],
        // Ongoing reminders: the day of inactivity they start at, and the days between two once the first
        // steps (config: reengagement_ongoing_gaps_days) are over.
        'reengagement.ongoing_start_days' => ['lovmi.notifications.reengagement_ongoing_start_days', 1, 90],
        'reengagement.ongoing_repeat_days' => ['lovmi.notifications.reengagement_ongoing_repeat_days', 7, 90],
    ];

    public function int(string $key): int
    {
        [$path, $min, $max] = self::EDITABLE[$key];
        $overrides = Cache::remember('lovmi:settings', 30, fn () => AppSetting::query()->pluck('value', 'key')->all());
        $value = $overrides[$key] ?? config($path);

        return max($min, min($max, (int) $value));
    }

    public function set(string $key, int $value, ?int $adminId = null): void
    {
        [, $min, $max] = self::EDITABLE[$key];
        AppSetting::query()->updateOrCreate(['key' => $key], ['value' => max($min, min($max, $value)), 'updated_by_id' => $adminId]);
        Cache::forget('lovmi:settings');
    }

    public function dailyLikeLimit(): int
    {
        return $this->int('likes.daily_limit');
    }
}
