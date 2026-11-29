<?php

namespace App\Services;

use App\Telegram\TelegramClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthCheck
{
    public function __construct(private readonly TelegramClient $telegram) {}

    /** @return array{ok: bool, checks: array<string, array{ok: bool, detail?: string}>} */
    public function run(bool $withTelegram = false): array
    {
        $checks = [
            'database' => $this->attempt(fn () => DB::selectOne('select 1 as ok')->ok === 1 ? null : 'unexpected'),
            'redis' => $this->attempt(fn () => (string) Redis::connection()->ping() !== '' ? null : 'no reply'),
            'queue' => $this->attempt(function () {
                $failed = DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count();
                $stuck = DB::table('notifications')->where('status', 'pending')->where('created_at', '<', now()->subMinutes(15))->count();

                return $stuck > 0 ? "{$stuck} notifications waiting over 15 minutes (is the queue worker running?)"
                    : ($failed > 50 ? "{$failed} failed jobs in 24h" : null);
            }),
            'updates' => $this->attempt(function () {
                $failed = DB::table('telegram_updates')->where('status', 'failed')->where('received_at', '>', now()->subHour())->count();

                return $failed > 20 ? "{$failed} failed updates in the last hour" : null;
            }),
        ];

        if ($withTelegram) {
            $checks['telegram'] = $this->attempt(function () {
                $me = (array) $this->telegram->call('getMe');
                $expected = (string) config('telegram.bot_username');

                return strcasecmp((string) ($me['username'] ?? ''), $expected) === 0 ? null : 'token does not belong to @'.$expected;
            });
        }

        return ['ok' => ! in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks];
    }

    private function attempt(callable $check): array
    {
        try {
            $problem = $check();

            return $problem === null ? ['ok' => true] : ['ok' => false, 'detail' => $problem];
        } catch (Throwable $e) {
            // Class name only: exception messages can contain connection strings.
            return ['ok' => false, 'detail' => class_basename($e)];
        }
    }
}
