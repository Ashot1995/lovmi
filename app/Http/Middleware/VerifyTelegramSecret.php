<?php

namespace App\Http\Middleware;

use App\Services\Metrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyTelegramSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('telegram.webhook_secret');
        $given = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        // Fails closed when no secret is configured. Constant-time comparison.
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            // Counted in Redis, not PostgreSQL: unauthenticated traffic must not cause database writes.
            \Illuminate\Support\Facades\RateLimiter::hit('webhook_rejected', 86400);

            abort(403);
        }

        return $next($request);
    }
}
