<?php

namespace App\Telegram;

use App\Jobs\ProcessTelegramUpdate;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Metrics;
use App\Services\UserResolver;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Entry point for every Telegram update, from polling or the webhook.
 * The telegram_updates primary key (update_id) guarantees each update is handled at most once.
 */
class UpdateProcessor
{
    public const TYPES = ['message', 'edited_message', 'callback_query', 'my_chat_member', 'pre_checkout_query', 'subscription'];

    public function __construct(
        private readonly TelegramClient $telegram,
        private readonly UserResolver $users,
        private readonly Router $router,
        private readonly Metrics $metrics,
    ) {}

    /**
     * @return string 'processed' | 'ignored' | 'duplicate' | 'queued' | 'invalid' | 'failed'
     */
    public function ingest(mixed $update, bool $async = false): string
    {
        if (! is_array($update) || ! is_int($update['update_id'] ?? null) || $update['update_id'] < 0) {
            $this->metrics->increment('updates_invalid');

            return 'invalid';
        }

        $type = 'unsupported';
        foreach (self::TYPES as $candidate) {
            if (is_array($update[$candidate] ?? null)) {
                $type = $candidate;
                break;
            }
        }

        $inserted = DB::table('telegram_updates')->insertOrIgnore([
            'update_id' => $update['update_id'],
            'type' => $type,
            'status' => $async ? 'received' : 'processing',
            'payload' => $async ? Crypt::encryptString(json_encode($update)) : null,
            'received_at' => now(),
        ]);

        if ($inserted !== 1) {
            $this->metrics->increment('updates_duplicate');

            return 'duplicate';
        }

        $this->metrics->increment('updates_received');

        // Telegram cancels a checkout that is not answered within 10 seconds, so a pre-checkout
        // query is never queued: it is answered inside the webhook request itself.
        if ($async && $type === 'pre_checkout_query') {
            DB::table('telegram_updates')->where('update_id', $update['update_id'])->update(['status' => 'processing', 'payload' => null]);

            return $this->run($update);
        }

        if ($async) {
            try {
                ProcessTelegramUpdate::dispatch($update['update_id']);
            } catch (Throwable $e) {
                // Queue unavailable: forget the row so Telegram's retry of this request is processed.
                DB::table('telegram_updates')->where('update_id', $update['update_id'])->delete();
                throw $e;
            }

            return 'queued';
        }

        return $this->run($update);
    }

    /** Processes an update that was stored by the webhook. Called from the queue. */
    public function processStored(int $updateId): string
    {
        // Claim it atomically so two workers can never run the same update.
        $claimed = DB::table('telegram_updates')->where('update_id', $updateId)
            ->where('status', 'received')
            ->update(['status' => 'processing', 'attempts' => DB::raw('attempts + 1')]);

        if ($claimed !== 1) {
            return 'duplicate';
        }

        $payload = TelegramUpdate::query()->whereKey($updateId)->value('payload');

        return is_array($payload) ? $this->run($payload) : $this->finish($updateId, 'ignored');
    }

    private function run(array $update): string
    {
        $id = $update['update_id'];
        $started = microtime(true);

        try {
            $status = $this->handle($update);
        } catch (Throwable $e) {
            $this->metrics->increment('updates_failed');
            // Log the failure, never the update content.
            Log::error('telegram.update_failed', [
                'update_id' => $id,
                'exception' => $e::class,
                // A database error message embeds the SQL bindings (member text): log only its code.
                'message' => $e instanceof QueryException ? 'SQLSTATE '.$e->getCode() : $this->telegram->redact($e->getMessage()),
                'at' => basename($e->getFile()).':'.$e->getLine(),
            ]);
            DB::table('telegram_updates')->where('update_id', $id)->update([
                'status' => 'failed', 'error' => mb_substr($e::class, 0, 190), 'processed_at' => now(), 'payload' => null,
            ]);
            $this->apologise($update);

            return 'failed';
        }

        $this->metrics->increment('update_ms_total', (int) round((microtime(true) - $started) * 1000));

        return $this->finish($id, $status);
    }

    private function finish(int $updateId, string $status): string
    {
        DB::table('telegram_updates')->where('update_id', $updateId)->update([
            'status' => $status, 'payload' => null, 'error' => null, 'processed_at' => now(),
        ]);
        $this->metrics->increment('updates_'.$status);

        return $status;
    }

    private function handle(array $update): string
    {
        if (isset($update['my_chat_member'])) {
            return $this->handleMembership($update['my_chat_member']);
        }
        // Payments are handled before routing and outside the per-member flow lock: a pre-checkout
        // query must be answered within 10 seconds, and payment events must never be swallowed by
        // a conversation flow or a rate limit.
        if (is_array($update['pre_checkout_query'] ?? null)) {
            $query = $update['pre_checkout_query'];
            if (! is_string($query['id'] ?? null) || ! is_int($query['from']['id'] ?? null)) {
                return 'ignored';
            }
            app(\App\Monetization\PaymentProcessor::class)->preCheckout($query);

            return 'processed';
        }
        if (is_array($update['subscription'] ?? null)) {
            app(\App\Monetization\PaymentProcessor::class)->subscriptionUpdated($update['subscription']);

            return 'processed';
        }
        $paymentMessage = $update['message'] ?? null;
        if (is_array($paymentMessage) && is_int($paymentMessage['from']['id'] ?? null)
            && (is_array($paymentMessage['successful_payment'] ?? null) || is_array($paymentMessage['refunded_payment'] ?? null))) {
            $processor = app(\App\Monetization\PaymentProcessor::class);
            is_array($paymentMessage['successful_payment'] ?? null)
                ? $processor->receivePayment($paymentMessage['successful_payment'], $paymentMessage['from']['id'])
                : $processor->receiveRefund($paymentMessage['refunded_payment'], $paymentMessage['from']['id']);

            return 'processed';
        }

        $message = is_array($update['message'] ?? null) ? $update['message'] : null;
        $callback = is_array($update['callback_query'] ?? null) ? $update['callback_query'] : null;
        if ($message === null && $callback === null) {
            return 'ignored'; // edited messages and unsupported update types
        }

        $from = $message['from'] ?? $callback['from'] ?? null;
        $chat = $message['chat'] ?? $callback['message']['chat'] ?? null;

        if (! is_array($from) || ! is_int($from['id'] ?? null) || $from['id'] <= 0 || ($from['is_bot'] ?? false) === true
            || ! is_array($chat) || ($chat['type'] ?? null) !== 'private' || ($chat['id'] ?? null) !== $from['id']) {
            return 'ignored'; // groups, channels, bots, malformed senders
        }
        if ($callback !== null && (! is_string($callback['id'] ?? null) || ! is_string($callback['data'] ?? null) || strlen($callback['data']) > 64)) {
            return 'ignored';
        }

        $telegramId = $from['id'];

        try {
            // One update at a time per member keeps conversation state consistent across workers.
            return Cache::lock('lovmi:tg:'.$telegramId, 90)->block(15, function () use ($from, $telegramId, $message, $callback) {
                $limit = config('lovmi.rate_limits.updates');
                $key = 'updates:'.$telegramId;
                if (RateLimiter::tooManyAttempts($key, (int) $limit['max'])) {
                    $this->metrics->increment('updates_rate_limited');
                    if ($callback !== null) {
                        $this->telegram->answerCallbackQuery($callback['id']);
                    }

                    return 'ignored';
                }
                RateLimiter::hit($key, (int) $limit['per_seconds']);

                [$user, $created] = $this->users->resolve($from);
                $this->router->dispatch(new Context($this->telegram, $user, $telegramId, $message, $callback, $created));

                return 'processed';
            });
        } catch (LockTimeoutException) {
            return 'ignored';
        }
    }

    /** The member must never be left with a spinning button and no answer. */
    private function apologise(array $update): void
    {
        $chatId = $update['message']['chat']['id'] ?? $update['callback_query']['message']['chat']['id'] ?? null;
        if (! is_int($chatId) || ($update['message']['chat']['type'] ?? $update['callback_query']['message']['chat']['type'] ?? null) !== 'private') {
            return;
        }

        try {
            if (is_string($update['callback_query']['id'] ?? null)) {
                $this->telegram->answerCallbackQuery($update['callback_query']['id']);
            }
            $locale = User::query()->where('telegram_id', $chatId)->value('locale') ?? config('lovmi.fallback_locale');
            $this->telegram->sendMessage($chatId, __('bot.errors.generic', [], $locale));
        } catch (Throwable) {
            // Best effort only.
        }
    }

    /** Re-queues webhook updates whose job was lost; gives up on updates stuck mid-processing. */
    public function sweep(): array
    {
        $requeued = DB::table('telegram_updates')->where('status', 'received')
            ->where('received_at', '<', now()->subMinutes(2))->where('received_at', '>', now()->subDay())
            ->limit(500)->pluck('update_id');
        foreach ($requeued as $id) {
            ProcessTelegramUpdate::dispatch((int) $id);
        }

        // Not replayed: replies may already have been sent, and a half-replayed action is worse.
        $abandoned = DB::table('telegram_updates')->where('status', 'processing')
            ->where('received_at', '<', now()->subMinutes(10))
            ->update(['status' => 'failed', 'error' => 'abandoned', 'payload' => null, 'processed_at' => now()]);

        return ['requeued' => $requeued->count(), 'abandoned' => $abandoned];
    }

    /** In private chats this update only arrives when the member blocks or unblocks the bot. */
    private function handleMembership(array $member): string
    {
        $chat = $member['chat'] ?? null;
        $status = $member['new_chat_member']['status'] ?? null;
        if (! is_array($chat) || ($chat['type'] ?? null) !== 'private' || ! is_int($chat['id'] ?? null)) {
            return 'ignored';
        }

        User::query()->where('telegram_id', $chat['id'])->update([
            'bot_blocked_at' => $status === 'kicked' ? now() : null,
        ]);

        return 'processed';
    }
}
