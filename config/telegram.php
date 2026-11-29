<?php

return [
    'bot_username' => env('TELEGRAM_BOT_USERNAME', 'Lovmi_bot'),

    // Never log, print or expose this value. See App\Telegram\TelegramClient.
    'bot_token' => env('TELEGRAM_BOT_TOKEN'),

    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    'api_base' => rtrim((string) env('TELEGRAM_API_BASE', 'https://api.telegram.org'), '/'),

    // HTTP timeouts for ordinary calls (seconds). Long polling adds its own timeout on top.
    'timeout' => 10,
    'connect_timeout' => 5,

    'polling' => [
        'timeout' => 25,
        'limit' => 50,
    ],

    'allowed_updates' => ['message', 'edited_message', 'callback_query', 'my_chat_member'],
];
