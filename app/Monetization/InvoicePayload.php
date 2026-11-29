<?php

namespace App\Monetization;

/**
 * Invoice payload = "lv1:<order public id>:<HMAC>". Telegram echoes it back in pre_checkout_query and
 * successful_payment; the HMAC (keyed with APP_KEY) makes forged or altered references detectable.
 * Max 128 bytes (Bot API limit).
 */
class InvoicePayload
{
    public static function make(string $orderPublicId): string
    {
        return 'lv1:'.$orderPublicId.':'.self::mac($orderPublicId);
    }

    /** Returns the order public id, or null when the payload is malformed or the signature does not match. */
    public static function parse(?string $payload): ?string
    {
        if ($payload === null || ! preg_match('/^lv1:([a-z0-9]{12,24}):([a-f0-9]{32})$/', $payload, $m)) {
            return null;
        }

        // Renewals echo the original payload for months: after an APP_KEY rotation the old key must
        // still verify (APP_PREVIOUS_KEYS), or every renewal would be charged but not granted.
        foreach ([config('app.key'), ...(array) config('app.previous_keys', [])] as $key) {
            if (filled($key) && hash_equals(self::mac($m[1], (string) $key), $m[2])) {
                return $m[1];
            }
        }

        return null;
    }

    private static function mac(string $orderPublicId, ?string $key = null): string
    {
        return substr(hash_hmac('sha256', 'invoice:'.$orderPublicId, $key ?? (string) config('app.key')), 0, 32);
    }
}
