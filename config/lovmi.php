<?php

return [
    'locales' => ['hy', 'ru', 'en'],
    'fallback_locale' => 'en',

    'support_contact' => env('LOVMI_SUPPORT_CONTACT'),

    'legal' => [
        'terms_version' => '2026-11-28',
        'privacy_version' => '2026-11-28',
    ],

    'min_age' => 18,
    'max_age' => 99,

    'likes' => [
        // Unique profile likes per identity per calendar day. Same for everyone in the free release.
        'daily_limit' => (int) env('LOVMI_DAILY_LIKE_LIMIT', 20),
        // The calendar day is evaluated in this timezone (reset at 00:00).
        'reset_timezone' => env('LOVMI_LIKE_RESET_TIMEZONE', 'UTC'),
    ],

    'profile' => [
        'name_min' => 2,
        'name_max' => 30,
        'bio_max' => 500,
        'max_photos' => 6,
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

    'chat' => [
        'message_max' => 1000,
        'retention_days' => 30,
        // Messages a user may send per window across all conversations.
        'rate_limit' => ['max' => 20, 'per_seconds' => 60],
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
        'reminder_after_days' => 7,
        'reminder_min_interval_days' => 7,
        'default_timezone' => 'Asia/Yerevan',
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
    ],

    // Future Telegram Stars monetisation. Everything is off and nothing reads a price.
    'features' => [
        'payments' => false,
        'premium' => false,
        'extra_likes' => false,
        'profile_boost' => false,
        'advanced_filters' => false,
    ],

    'countries' => ['AM', 'GE', 'RU', 'US', 'FR', 'DE'],
];
