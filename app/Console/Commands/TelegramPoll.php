<?php

namespace App\Console\Commands;

use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use App\Telegram\UpdateProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll {--once : Fetch one batch and exit} {--delete-webhook : Remove an existing webhook first (asks for confirmation)}';

    protected $description = 'Receive Telegram updates with long polling (local development).';

    private bool $running = true;

    public function handle(TelegramClient $telegram, UpdateProcessor $processor): int
    {
        if (! $telegram->isConfigured()) {
            $this->error('TELEGRAM_BOT_TOKEN is not set in .env.');

            return self::FAILURE;
        }

        try {
            $me = (array) $telegram->call('getMe');
            $webhook = (array) $telegram->call('getWebhookInfo');
        } catch (TelegramApiException $e) {
            $this->error('Could not reach Telegram: '.$e->getMessage());

            return self::FAILURE;
        }

        $expected = (string) config('telegram.bot_username');
        if (strcasecmp((string) ($me['username'] ?? ''), $expected) !== 0) {
            $this->error("The token belongs to @{$me['username']}, but TELEGRAM_BOT_USERNAME is @{$expected}. Refusing to start.");

            return self::FAILURE;
        }

        // Polling and webhooks are mutually exclusive, and a live webhook must not be removed silently.
        if (filled($webhook['url'] ?? null)) {
            $host = parse_url($webhook['url'], PHP_URL_HOST);
            if (! $this->option('delete-webhook') || ! $this->confirm("A webhook is set on {$host}. Remove it and switch this bot to polling?")) {
                $this->error("A webhook is configured ({$host}). Polling would conflict with it. Re-run with --delete-webhook to switch, or keep using the webhook.");

                return self::FAILURE;
            }
            $telegram->call('deleteWebhook', ['drop_pending_updates' => false]);
            $this->info('Webhook removed. Pending updates were kept.');
        }

        // Only one poller per bot: a second one would get 409 Conflict from Telegram.
        $lock = Cache::lock('lovmi:telegram-poll', 60);
        if (! $lock->get()) {
            $this->error('Another telegram:poll process is already running.');

            return self::FAILURE;
        }

        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            $stop = function () {
                $this->running = false;
                $this->line('Stopping after the current batch…');
            };
            pcntl_signal(SIGINT, $stop);
            pcntl_signal(SIGTERM, $stop);
        }

        $this->info("Polling as @{$me['username']}. Press Ctrl+C to stop.");
        $offset = null;
        $failures = 0;
        $timeout = (int) config('telegram.polling.timeout');

        try {
            while ($this->running) {
                $lock->forceRelease();
                $lock = Cache::lock('lovmi:telegram-poll', $timeout + 60);
                $lock->get();

                try {
                    $updates = (array) $telegram->call('getUpdates', [
                        'offset' => $offset,
                        'limit' => (int) config('telegram.polling.limit'),
                        'timeout' => $this->option('once') ? 0 : $timeout,
                        'allowed_updates' => config('telegram.allowed_updates'),
                    ], $timeout + 10);
                    $failures = 0;
                } catch (TelegramApiException $e) {
                    if ($e->isConflict()) {
                        $this->error('Telegram reports a conflict: another poller or a webhook is active for this bot.');

                        return self::FAILURE;
                    }
                    if ($e->errorCode === 401) {
                        $this->error('Telegram rejected the bot token.');

                        return self::FAILURE;
                    }
                    // Network problems, 5xx and rate limits: back off and keep going.
                    $wait = $e->retryAfter ?? min(60, 2 ** min(++$failures, 6));
                    $this->warn("Telegram error ({$e->errorCode}), retrying in {$wait}s.");
                    $this->pause($wait);

                    continue;
                }

                foreach ($updates as $update) {
                    $status = $processor->ingest($update);
                    if (is_array($update) && is_int($update['update_id'] ?? null)) {
                        // Confirm only what has been stored: the next getUpdates acknowledges it.
                        $offset = $update['update_id'] + 1;
                    }
                    if ($this->output->isVerbose()) {
                        $this->line(sprintf('update %s → %s', $update['update_id'] ?? '?', $status));
                    }
                }

                if ($this->option('once')) {
                    if ($offset !== null) {
                        $telegram->call('getUpdates', ['offset' => $offset, 'limit' => 1, 'timeout' => 0]);
                    }
                    break;
                }
            }
        } finally {
            $lock->forceRelease();
        }

        $this->info('Polling stopped.');

        return self::SUCCESS;
    }

    private function pause(int $seconds): void
    {
        for ($i = 0; $i < $seconds && $this->running; $i++) {
            sleep(1);
        }
    }
}
