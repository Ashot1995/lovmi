<?php

namespace App\Telegram;

use App\Services\Metrics;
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

            $url = config('telegram.api_base')."/bot{$token}/{$method}";

            if ($files !== []) {
                foreach ($files as $field => $file) {
                    $request = $request->attach($field, $file['contents'], $file['filename']);
                }
                $response = $request->post($url, array_map(
                    fn ($value) => is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value,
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

    /** @param  list<string>  $fileIds  2-10 photos */
    public function sendMediaGroup(int $chatId, array $fileIds, array $extra = []): mixed
    {
        return $this->call('sendMediaGroup', [
            'chat_id' => $chatId,
            'media' => array_map(fn (string $id) => ['type' => 'photo', 'media' => $id], array_values($fileIds)),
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
        $file = (array) $this->call('getFile', ['file_id' => $fileId]);
        $path = (string) ($file['file_path'] ?? '');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        try {
            $response = Http::timeout(20)->get(config('telegram.api_base').'/file/bot'.config('telegram.bot_token').'/'.$path);
        } catch (Throwable $e) {
            Log::warning('telegram.download_error', ['error' => $this->redact($e->getMessage())]);

            return null;
        }

        return $response->successful() ? $response->body() : null;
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
