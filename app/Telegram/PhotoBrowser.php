<?php

namespace App\Telegram;

use App\Models\Profile;
use App\Services\TelegramContact;

/**
 * Browsing a profile's photos on its card: "⬅️ Previous · 1/3 · Next ➡️" changes the card's photo in place
 * (editMessageMedia), keeping its caption and every other button (Like, Skip, Report …). Callers check that
 * the member may see the profile before calling navigate(); the photo list is always read from the database.
 */
class PhotoBrowser
{
    /**
     * The navigation row for a card, or an empty row for fewer than two photos. $base is the callback prefix
     * (e.g. "d:pv:<public id>"); each button appends ":<index>".
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function row(Context $ctx, string $base, int $count, int $index = 0): array
    {
        $count = min($count, (int) config('lovmi.profile.max_photos'));
        if ($count < 2) {
            return [];
        }
        $index = (($index % $count) + $count) % $count;

        return [
            [$ctx->t('buttons.photo_prev'), $base.':'.(($index - 1 + $count) % $count)],
            // The counter is a label; Telegram buttons need data, and an unknown prefix is answered silently.
            [($index + 1).'/'.$count, 'noop'],
            [$ctx->t('buttons.photo_next'), $base.':'.(($index + 1) % $count)],
        ];
    }

    /** The keyboard without tg:// profile links (rows left empty are dropped: Telegram expects none). */
    private static function withoutProfileLinks(array $rows): array
    {
        return array_values(array_filter(array_map(fn ($row) => array_values(array_filter((array) $row,
            fn ($button) => ! str_starts_with((string) (is_array($button) ? ($button['url'] ?? '') : ''), 'tg://'))), $rows)));
    }

    private static function isNavRow(mixed $row, string $base): bool
    {
        return collect((array) $row)->contains(fn ($button) => is_array($button)
            && (str_starts_with((string) ($button['callback_data'] ?? ''), $base.':') || ($button['callback_data'] ?? null) === 'noop'));
    }

    public function navigate(Context $ctx, Profile $profile, int $index, string $base): void
    {
        // Only the photos other members see (older profiles may keep more than the current maximum).
        $photos = $profile->photos()->limit((int) config('lovmi.profile.max_photos'))->get()->values();
        $count = $photos->count();
        $message = $ctx->callback['message'] ?? null;
        $messageId = $ctx->callbackMessageId();

        // Only a card that is a photo message can change its photo; anything else is an old or foreign button.
        if ($messageId === null || ! is_array($message) || ! isset($message['photo'])) {
            $ctx->answer($ctx->t('errors.expired'));

            return;
        }
        $rows = is_array($message['reply_markup']['inline_keyboard'] ?? null) ? $message['reply_markup']['inline_keyboard'] : [];
        if ($count < 2) {
            // The owner removed photos since the card was sent: the browsing row goes, the rest stays.
            $ctx->answer($ctx->t('discovery.no_more_photos'));
            $rows = array_values(array_filter($rows, fn ($row) => ! self::isNavRow($row, $base)));
            try {
                $ctx->tg->editReplyMarkup($ctx->chatId, $messageId, ['inline_keyboard' => $rows]);
            } catch (TelegramApiException $e) {
                if (! TelegramContact::isPrivacyRefusal($e)) {
                    throw $e;
                }
                $ctx->tg->editReplyMarkup($ctx->chatId, $messageId, ['inline_keyboard' => self::withoutProfileLinks($rows)]);
            }

            return;
        }
        $index = (($index % $count) + $count) % $count;

        $nav = Keyboard::inline([self::row($ctx, $base, $count, $index)])['inline_keyboard'][0];
        $replaced = false;
        foreach ($rows as $i => $row) {
            if (self::isNavRow($row, $base)) {
                $rows[$i] = $nav;
                $replaced = true;
            }
        }
        if (! $replaced) {
            array_unshift($rows, $nav);
        }

        // Telegram returns the caption as text plus entities: sent back unchanged, so the card keeps its text.
        $media = ['type' => 'photo', 'media' => $photos[$index]->telegram_file_id];
        if (isset($message['caption']) && is_string($message['caption'])) {
            $media['caption'] = $message['caption'];
            if (is_array($message['caption_entities'] ?? null)) {
                $media['caption_entities'] = $message['caption_entities'];
            }
        }

        $edit = fn (array $rows) => $ctx->tg->call('editMessageMedia', [
            'chat_id' => $ctx->chatId,
            'message_id' => $messageId,
            'media' => $media,
            'reply_markup' => ['inline_keyboard' => array_values($rows)],
        ]);
        try {
            try {
                $edit($rows);
            } catch (TelegramApiException $e) {
                if (! TelegramContact::isPrivacyRefusal($e)) {
                    throw $e;
                }
                // The person's privacy settings no longer allow their tg:// profile link (match cards): the card
                // keeps every other button and loses only that link, as when a card is first sent.
                $edit(self::withoutProfileLinks($rows));
            }
        } catch (TelegramApiException $e) {
            if (! $e->isStaleInteraction()) {
                throw $e;
            }
            if (! str_contains(strtolower($e->description), 'not modified')) {
                $ctx->answer($ctx->t('errors.expired'));

                return;
            }
        }
        $ctx->answer();
    }
}
