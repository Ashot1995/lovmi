<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/** Logging tap: strips bot tokens and other secrets from every record before it is written. */
class RedactSecrets
{
    private const SENSITIVE_KEYS = ['token', 'password', 'secret', 'authorization', 'cookie', 'text', 'body', 'caption', 'bio', 'message_text'];

    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getLogger()->getHandlers() as $handler) {
            $handler->pushProcessor(fn (LogRecord $record) => $record->with(
                message: self::scrub($record->message),
                context: self::scrubArray($record->context),
            ));
        }
    }

    public static function scrub(string $text): string
    {
        $text = preg_replace('~\d{6,12}:[A-Za-z0-9_-]{30,}~', '[redacted-token]', $text) ?? $text;
        foreach ([config('telegram.bot_token'), config('telegram.webhook_secret')] as $secret) {
            if (is_string($secret) && strlen($secret) >= 8) {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }

        return $text;
    }

    public static function scrubArray(array $context, int $depth = 0): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_string($value)) {
                $context[$key] = self::scrub($value);
            } elseif (is_array($value) && $depth < 4) {
                $context[$key] = self::scrubArray($value, $depth + 1);
            }
        }

        return $context;
    }
}
