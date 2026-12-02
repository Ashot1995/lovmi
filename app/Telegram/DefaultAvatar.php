<?php

namespace App\Telegram;

use Illuminate\Support\Facades\Cache;

/**
 * The neutral avatar shown on a profile card that has no photo (photos are optional). The image ships with
 * the code (resources/images/default-avatar.png); it is uploaded once and Telegram's file id is cached, so
 * later cards reuse it. A cached id Telegram no longer accepts is dropped and the image uploaded again.
 */
class DefaultAvatar
{
    public const CACHE_KEY = 'lovmi:tg:default_avatar_file_id';

    public function send(TelegramClient $tg, int $chatId, ?string $caption = null, ?array $markup = null, array $extra = []): array
    {
        $fileId = Cache::get(self::CACHE_KEY);
        if (is_string($fileId) && $fileId !== '') {
            try {
                return $tg->sendPhoto($chatId, $fileId, $caption, $markup, $extra);
            } catch (TelegramApiException $e) {
                if (! self::isBadFile($e)) {
                    throw $e;
                }
                Cache::forget(self::CACHE_KEY);
            }
        }

        $result = (array) $tg->call('sendPhoto', [
            'chat_id' => $chatId,
            'caption' => $caption,
            'parse_mode' => 'HTML',
            'reply_markup' => $markup,
        ] + $extra, 30, ['photo' => ['contents' => (string) file_get_contents(self::path()), 'filename' => 'avatar.png']]);

        $sizes = is_array($result['photo'] ?? null) ? $result['photo'] : [];
        $largest = collect($sizes)->filter(fn ($size) => is_array($size) && is_string($size['file_id'] ?? null))
            ->sortByDesc(fn (array $size) => (int) ($size['width'] ?? 0))->first();
        if ($largest !== null) {
            Cache::forever(self::CACHE_KEY, $largest['file_id']);
        }

        return $result;
    }

    public static function path(): string
    {
        return resource_path('images/default-avatar.png');
    }

    private static function isBadFile(TelegramApiException $e): bool
    {
        $description = strtolower($e->description);

        return $e->errorCode === 400 && (str_contains($description, 'file identifier') || str_contains($description, 'wrong file')
            || str_contains($description, 'file reference'));
    }
}
