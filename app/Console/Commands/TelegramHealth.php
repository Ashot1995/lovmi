<?php

namespace App\Console\Commands;

use App\Services\HealthCheck;
use Illuminate\Console\Command;

class TelegramHealth extends Command
{
    protected $signature = 'lovmi:health {--telegram : Also call getMe and getWebhookInfo}';

    protected $description = 'Check the database, Redis, queue and (optionally) the Telegram bot.';

    public function handle(HealthCheck $health): int
    {
        $result = $health->run($this->option('telegram'));
        $this->table(['Check', 'Status', 'Detail'], array_map(
            fn (string $name, array $check) => [$name, $check['ok'] ? 'ok' : 'FAIL', $check['detail'] ?? ''],
            array_keys($result['checks']), $result['checks'],
        ));

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
