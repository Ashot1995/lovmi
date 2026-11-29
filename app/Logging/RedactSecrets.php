<?php

namespace App\Logging;

use Illuminate\Database\QueryException;
use Illuminate\Log\Logger;
use Monolog\LogRecord;
use Throwable;

/** Logging tap: strips bot tokens and other secrets from every record before it is written. */
class RedactSecrets
{
    private const SENSITIVE_KEYS = ['token', 'password', 'secret', 'authorization', 'cookie', 'text', 'body', 'caption', 'bio', 'message_text'];

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (! $monolog instanceof \Monolog\Logger) {
            return;
        }
        foreach ($monolog->getHandlers() as $handler) {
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

    /**
     * An exception as loggable data without personal data: a database error keeps its SQL but not the
     * bound values (which can be member text), and the trace keeps file, line and function only (never
     * argument values).
     */
    public static function describe(Throwable $e, int $depth = 0): array
    {
        $message = $e instanceof QueryException
            ? 'SQLSTATE['.$e->getCode().'] in: '.$e->getSql()
            : self::scrub($e->getMessage());

        return array_filter([
            'class' => $e::class,
            'message' => mb_substr($message, 0, 2000),
            'file' => $e->getFile().':'.$e->getLine(),
            'trace' => array_slice(array_map(
                fn (array $frame): string => ($frame['file'] ?? '?').':'.($frame['line'] ?? '?').' '.($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? ''),
                $e->getTrace(),
            ), 0, 30),
            'previous' => $e->getPrevious() !== null && $depth < 2 ? self::describe($e->getPrevious(), $depth + 1) : null,
        ]);
    }

    public static function scrubArray(array $context, int $depth = 0): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_string($value)) {
                $context[$key] = self::scrub($value);
            } elseif ($value instanceof Throwable) {
                $context[$key] = self::describe($value);
            } elseif (is_array($value) && $depth < 4) {
                $context[$key] = self::scrubArray($value, $depth + 1);
            }
        }

        return $context;
    }
}
