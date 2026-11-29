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
        'chat.retention_days' => ['lovmi.chat.retention_days', 1, 365],
        // At least two independent reporters, so one account cannot hide someone.
        'moderation.auto_hide_reports' => ['lovmi.moderation.auto_hide_reports', 2, 100],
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
