<?php

namespace App\Services;

/**
 * Pseudonymous, keyed hash of a Telegram id. Lets daily limits and bans follow a person across
 * account deletion without keeping the Telegram id itself.
 */
class IdentityHasher
{
    public function hash(int $telegramId): string
    {
        return hash_hmac('sha256', 'tg:'.$telegramId, (string) config('app.key'));
    }
}
