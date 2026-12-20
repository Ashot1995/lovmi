<?php

return [
    'locales' => ['hy', 'ru', 'en'],
    'fallback_locale' => 'en',

    'support_contact' => env('LOVMI_SUPPORT_CONTACT'),

    'legal' => [
        'terms_version' => '2026-11-29',
        'privacy_version' => '2026-11-29.2', // age instead of birth date
        'purchase_terms_version' => '2026-11-29',
    ],

    'min_age' => 18,
    'max_age' => 100,

    'likes' => [
        // Unique profile likes per identity per calendar day. Same for everyone in the free release.
        'daily_limit' => (int) env('LOVMI_DAILY_LIKE_LIMIT', 20),
        // The calendar day is evaluated in this timezone (reset at 00:00).
        'reset_timezone' => env('LOVMI_LIKE_RESET_TIMEZONE', 'UTC'),
        // 💌 Like with a personal message: maximum length (the database allows at most 300).
        'message_max' => 300,
    ],

    'profile' => [
        'name_min' => 2,
        'name_max' => 30,
        'bio_max' => 500,
        // Shown together as a Telegram album. Profiles that already had more keep them (nothing is deleted);
        // only the first max_photos are shown, and no more can be added until some are removed.
        'max_photos' => 3,
        'photo_min_side' => 200,
        'photo_max_bytes' => 10 * 1024 * 1024,
        // Coordinates are rounded to this many decimals before they are stored (2 ≈ 1.1 km).
        'coordinate_precision' => 2,
        // A shared location is attached to the nearest known city within this radius.
        'nearest_city_km' => 40,
    ],

    'discovery' => [
        'skip_cooldown_days' => 14,
        'default_distance_km' => 50,
        'distance_options_km' => [5, 10, 25, 50, 100, 300],
        'default_age_spread' => 10,
        // Profiles become "inactive" for ranking after this many days without activity.
        'activity_window_days' => 30,
        'new_profile_days' => 7,
        'weights' => [
            'proximity' => 30,
            'activity' => 25,
            'completeness' => 10,
            'new_profile' => 15,
            'exposure' => 15,
            'liked_me' => 20,
            'jitter' => 10,
        ],
    ],

    'content' => [
        // Case-insensitive substrings rejected in names and bios (typical off-platform funnels).
        'blocked_terms' => ['whatsapp', 'viber', 'onlyfans', 'escort', 'эскорт', 'интим услуги', 'crypto invest', 'casino', 'казино'],
    ],

    'rate_limits' => [
        // Incoming Telegram updates per user.
        'updates' => ['max' => 40, 'per_seconds' => 30],
        'reports' => ['max' => 10, 'per_seconds' => 86400],
        'appeals' => ['max' => 3, 'per_seconds' => 86400],
    ],

    'moderation' => [
        // When true a profile is not discoverable until a moderator approves it.
        'premoderation' => false,
        // Open reports from distinct people after which a profile is hidden pending review.
        'auto_hide_reports' => 5,
    ],

    'notifications' => [
        // Re-engagement (admin panel → Re-engagement): at least this many days between two automatic
        // messages to the same member; thresholds, texts and switches per kind are in reengagement_campaigns.
        'reengagement_min_interval_days' => 2,
        // A day-based message is sent only within this many days after its threshold is reached (members
        // inactive for months are not suddenly messaged when a threshold is changed or the feature starts).
        'reengagement_catch_up_days' => 3,
        // Ongoing reminders for members who stay away after the messages above: the first one on this day of
        // inactivity, the next ones after these gaps (14, 20, 30, 45, 60), then one every "repeat" days (90,
        // 120, …) until the member returns. Start and repeat are edited in the admin panel.
        'reengagement_ongoing_start_days' => 14,
        'reengagement_ongoing_gaps_days' => [6, 10, 15, 15],
        'reengagement_ongoing_repeat_days' => 30,
        'default_timezone' => 'Asia/Yerevan',
    ],

    // Registration funnel (admin): inactivity after which an unfinished registration counts as abandoned.
    'registration' => [
        'abandon_after_hours' => (int) env('LOVMI_REGISTRATION_ABANDON_AFTER_HOURS', 24),
    ],

    'retention' => [
        'telegram_updates_days' => 7,
        'notifications_days' => 30,
        // Pseudonymous identity hash + reports kept after deletion for abuse prevention.
        'deleted_account_days' => 90,
        // An identity that declared itself under 18 stays locked this long after deleting the account.
        'underage_lock_days' => 365,
        // Unfinished registrations are deleted after this many days without activity.
        'abandoned_registration_days' => 30,
        'audit_logs_days' => 365,
        'conversation_state_days' => 30,
        // Raw payment inbox rows (Telegram ids, payloads) once settled; the payments table keeps the accounting record.
        'payment_events_days' => 400,
    ],

    // Defaults for monetisation numbers; the live values are edited in the admin panel (app_settings).
    // Feature switches live in the feature_flags table (App\Monetization\Features), not here.
    // Synthetic members created by `db:seed` (local and testing only).
    'seed_members' => (int) env('LOVMI_SEED_MEMBERS', 50),

    'monetization' => [
        // Readiness check for `lovmi:payments`: highest Premium price in Stars that keeps one purchase within the
        // ~$3 target: Stars are bought in packs, and the next pack above 100 Stars costs more than $3
        // (100-Star pack ≈ $1.99 on the US App Store, 2026-11-29; see docs/MONETIZATION.md).
        'premium_max_stars' => (int) env('LOVMI_PREMIUM_MAX_STARS', 100),
        'premium_daily_super_likes' => 3,
        'premium_monthly_boost_credits' => 1,
        // Anti-spam ceiling on Premium's "unlimited" likes per day.
        'premium_daily_like_safety_cap' => 500,
        'boost_credit_minutes' => 30,
        'undo_daily_limit' => 20,
        'undo_window_minutes' => 60,
        'priority_premium_weight' => 12,
        'priority_boost_weight' => 35,
        'ads_interval' => 20,
        'order_ttl_minutes' => 60,
        // Days a paid subscription period lasts (Telegram Stars subscriptions are 30 days).
        'subscription_days' => 30,
        // Telegram sends no "renewal failed" event: an auto-renewing subscription keeps access this long
        // past its period end while the renewal payment arrives, then lapses.
        'renewal_grace_hours' => 12,
        'support_contact' => env('LOVMI_PAYMENT_SUPPORT_CONTACT'),
    ],

    'countries' => ['AM', 'GE', 'RU', 'US', 'FR', 'DE'],
];
