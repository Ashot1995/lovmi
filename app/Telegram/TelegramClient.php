<?php

namespace App\Telegram;

use App\Services\Metrics;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Thin wrapper around the official Bot API. The token only ever appears in the request URL,
 * which is never logged; every error message is redacted before it leaves this class.
 */
class TelegramClient
{
    public function __construct(private readonly Metrics $metrics) {}

    public function isConfigured(): bool
    {
        return filled(config('telegram.bot_token'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, array{contents: string, filename: string}>  $files
     *
     * @throws TelegramApiException
     */
    public function call(string $method, array $params = [], ?int $timeout = null, array $files = []): mixed
    {
        $token = (string) config('telegram.bot_token');
        if ($token === '') {
            throw new TelegramApiException($method, 0, 'Bot token is not configured.');
        }

        $params = array_filter($params, fn ($value) => $value !== null);

        try {
            $request = Http::timeout($timeout ?? (int) config('telegram.timeout'))
                ->connectTimeout((int) config('telegram.connect_timeout'))
                ->acceptJson();

            $url = config('telegram.api_base')."/bot{$token}".(config('telegram.test_environment') ? '/test' : '')."/{$method}";

            if ($files !== []) {
                foreach ($files as $field => $file) {
                    $request = $request->attach($field, $file['contents'], $file['filename']);
                }
                $response = $request->post($url, array_map(
                    fn ($value) => match (true) {
                        is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
                        is_bool($value) => $value ? 'true' : 'false',
                        default => $value,
                    },
                    $params,
                ));
            } else {
                $response = $request->asJson()->post($url, $params);
            }
        } catch (Throwable $e) {
            $this->metrics->increment('telegram_api_failures');
            $description = $this->redact($e->getMessage());
            Log::warning('telegram.network_error', ['method' => $method, 'error' => $description]);

            throw new TelegramApiException($method, 0, $description, null, true);
        }

        $body = $response->json();

        if (! is_array($body) || ($body['ok'] ?? false) !== true) {
            $code = (int) ($body['error_code'] ?? $response->status());
            $description = $this->redact((string) ($body['description'] ?? 'Unexpected response'));
            $retryAfter = isset($body['parameters']['retry_after']) ? (int) $body['parameters']['retry_after'] : null;
            $exception = new TelegramApiException($method, $code, $description, $retryAfter);

            if (! $exception->isStaleInteraction() && ! $exception->isRecipientUnavailable()) {
                $this->metrics->increment('telegram_api_failures');
                Log::warning('telegram.api_error', ['method' => $method, 'code' => $code, 'description' => $description, 'retry_after' => $retryAfter]);
            }

            throw $exception;
        }

        return $body['result'] ?? null;
    }

    public function redact(string $text): string
    {
        $token = (string) config('telegram.bot_token');
        if ($token !== '') {
            $text = str_replace($token, '[redacted]', $text);
        }

        return (string) preg_replace('~/bot\d+:[A-Za-z0-9_-]+~', '/bot[redacted]', $text);
    }

    public function sendMessage(int $chatId, string $text, ?array $replyMarkup = null, array $extra = []): array
    {
        return (array) $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $replyMarkup,
        ] + $extra);
    }

    public function sendPhoto(int $chatId, string $fileId, ?string $caption = null, ?array $replyMarkup = null, array $extra = []): array
    {
        return (array) $this->call('sendPhoto', [
            'chat_id' => $chatId,
            'photo' => $fileId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
            'reply_markup' => $replyMarkup,
        ] + $extra);
    }

    /**
     * An album; a caption (HTML) on the first photo is shown under the whole album, inside the same bubble.
     *
     * @param  list<string>  $fileIds  2-10 photos
     */
    public function sendMediaGroup(int $chatId, array $fileIds, array $extra = [], ?string $caption = null): mixed
    {
        $media = array_map(fn (string $id) => ['type' => 'photo', 'media' => $id], array_values($fileIds));
        if ($caption !== null && $media !== []) {
            $media[0] += ['caption' => $caption, 'parse_mode' => 'HTML'];
        }

        return $this->call('sendMediaGroup', [
            'chat_id' => $chatId,
            'media' => $media,
        ] + $extra);
    }

    public function sendDocument(int $chatId, string $filename, string $contents, ?string $caption = null): mixed
    {
        return $this->call('sendDocument', ['chat_id' => $chatId, 'caption' => $caption], 30, [
            'document' => ['contents' => $contents, 'filename' => $filename],
        ]);
    }

    public function editReplyMarkup(int $chatId, int $messageId, ?array $replyMarkup = null): void
    {
        $this->quietly(fn () => $this->call('editMessageReplyMarkup', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'reply_markup' => $replyMarkup ?? ['inline_keyboard' => []],
        ]));
    }

    public function editText(int $chatId, int $messageId, string $text, ?array $replyMarkup = null): void
    {
        $this->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $replyMarkup,
        ]);
    }

    public function answerCallbackQuery(string $id, ?string $text = null, bool $alert = false): void
    {
        $this->quietly(fn () => $this->call('answerCallbackQuery', [
            'callback_query_id' => $id,
            'text' => $text,
            'show_alert' => $alert ?: null,
        ]));
    }

    /** Downloads a file for the admin photo proxy. The tokenised URL never leaves the server. */
    public function downloadFile(string $fileId): ?string
    {
        // Telegram keeps a file path valid for at least an hour: cache it, so a review page with many
        // photos costs one getFile per photo per 50 minutes instead of one per view.
        $path = (string) Cache::remember('lovmi:tg:file:'.sha1($fileId), now()->addMinutes(50), function () use ($fileId): string {
            $file = (array) $this->call('getFile', ['file_id' => $fileId]);

            return (string) ($file['file_path'] ?? '');
        });
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        try {
            // The test environment serves files under /file/bot<token>/test/<path>, like the methods.
            $response = Http::timeout(20)->get(config('telegram.api_base').'/file/bot'.config('telegram.bot_token').(config('telegram.test_environment') ? '/test' : '').'/'.$path);
        } catch (Throwable $e) {
            Log::warning('telegram.download_error', ['error' => $this->redact($e->getMessage())]);

            return null;
        }

        return $response->successful() ? $response->body() : null;
    }

    /** ChatFullInfo for a private chat with a member (has_private_forwards tells whether tg://user links work). */
    public function getChat(int $chatId): array
    {
        return (array) $this->call('getChat', ['chat_id' => $chatId]);
    }

    // --- Telegram Stars -------------------------------------------------------------------------

    /** One-time purchase invoice in Stars (provider_token empty, exactly one price item). */
    public function sendStarsInvoice(int $chatId, string $title, string $description, string $payload, string $label, int $stars, ?array $replyMarkup = null): array
    {
        return (array) $this->call('sendInvoice', [
            'chat_id' => $chatId, 'title' => $title, 'description' => $description, 'payload' => $payload,
            'provider_token' => '', 'currency' => 'XTR', 'prices' => [['label' => $label, 'amount' => $stars]],
            'reply_markup' => $replyMarkup,
        ]);
    }

    /** Subscriptions can only be sold through an invoice link with subscription_period = 2592000 (30 days). */
    public function createStarsSubscriptionLink(string $title, string $description, string $payload, string $label, int $stars): string
    {
        return (string) $this->call('createInvoiceLink', [
            'title' => $title, 'description' => $description, 'payload' => $payload,
            'provider_token' => '', 'currency' => 'XTR', 'prices' => [['label' => $label, 'amount' => $stars]],
            'subscription_period' => 2592000,
        ]);
    }

    public function answerPreCheckoutQuery(string $queryId, bool $ok, ?string $error = null): void
    {
        $this->call('answerPreCheckoutQuery', ['pre_checkout_query_id' => $queryId, 'ok' => $ok, 'error_message' => $ok ? null : $error], 8);
    }

    public function refundStarPayment(int $telegramUserId, string $chargeId): bool
    {
        return (bool) $this->call('refundStarPayment', ['user_id' => $telegramUserId, 'telegram_payment_charge_id' => $chargeId]);
    }

    public function editUserStarSubscription(int $telegramUserId, string $chargeId, bool $canceled): bool
    {
        return (bool) $this->call('editUserStarSubscription', ['user_id' => $telegramUserId, 'telegram_payment_charge_id' => $chargeId, 'is_canceled' => $canceled]);
    }

    public function getStarTransactions(int $offset = 0, int $limit = 100): array
    {
        return (array) ($this->call('getStarTransactions', ['offset' => $offset, 'limit' => $limit], 20)['transactions'] ?? []);
    }

    /** Runs a cosmetic call whose stale-interaction failures do not matter. */
    private function quietly(callable $callback): void
    {
        try {
            $callback();
        } catch (TelegramApiException $e) {
            if (! $e->isStaleInteraction() && ! $e->isRecipientUnavailable() && ! $e->network) {
                throw $e;
            }
        }
    }
}
