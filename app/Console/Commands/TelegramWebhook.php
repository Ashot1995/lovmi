<?php

namespace App\Console\Commands;

use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Illuminate\Console\Command;

class TelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {action : info, set or delete} {--url= : Public HTTPS base URL for "set"} {--force : Skip the confirmation}';

    protected $description = 'Inspect, set or delete the production webhook. Never changes anything without confirmation.';

    public function handle(TelegramClient $telegram): int
    {
        try {
            $info = (array) $telegram->call('getWebhookInfo');
            $current = (string) ($info['url'] ?? '');

            switch ($this->argument('action')) {
                case 'info':
                    $this->table(['Field', 'Value'], [
                        ['mode', $current === '' ? 'polling (no webhook)' : 'webhook'],
                        ['url', $current === '' ? '—' : $current],
                        ['pending updates', $info['pending_update_count'] ?? 0],
                        ['last error', $telegram->redact((string) ($info['last_error_message'] ?? '—'))],
                    ]);

                    return self::SUCCESS;

                case 'set':
                    $base = rtrim((string) ($this->option('url') ?: config('app.url')), '/');
                    $secret = (string) config('telegram.webhook_secret');
                    if (! str_starts_with($base, 'https://')) {
                        $this->error('Telegram requires an HTTPS URL.');

                        return self::FAILURE;
                    }
                    if (! preg_match('/^[A-Za-z0-9_-]{16,256}$/', $secret)) {
                        $this->error('TELEGRAM_WEBHOOK_SECRET must be 16-256 characters of A-Z, a-z, 0-9, _ and -.');

                        return self::FAILURE;
                    }
                    $url = $base.'/telegram/webhook';
                    if (! $this->option('force') && ! $this->confirm("Point the bot at {$url}? Polling will stop working.")) {
                        return self::FAILURE;
                    }
                    $telegram->call('setWebhook', [
                        'url' => $url,
                        'secret_token' => $secret,
                        'allowed_updates' => config('telegram.allowed_updates'),
                        'max_connections' => 40,
                        'drop_pending_updates' => false,
                    ]);
                    $this->info('Webhook set.');

                    return self::SUCCESS;

                case 'delete':
                    if ($current === '') {
                        $this->info('No webhook is set.');

                        return self::SUCCESS;
                    }
                    if (! $this->option('force') && ! $this->confirm("Remove the webhook {$current}?")) {
                        return self::FAILURE;
                    }
                    $telegram->call('deleteWebhook', ['drop_pending_updates' => false]);
                    $this->info('Webhook removed.');

                    return self::SUCCESS;
            }
        } catch (TelegramApiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->error('Unknown action. Use info, set or delete.');

        return self::FAILURE;
    }
}
