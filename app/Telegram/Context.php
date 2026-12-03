<?php

namespace App\Telegram;

use App\Models\ConversationState;
use App\Models\User;

/** Everything a handler needs to answer one incoming update from one member. */
final class Context
{
    private bool $callbackAnswered = false;

    private ConversationState|false|null $state = false;

    public function __construct(
        public readonly TelegramClient $tg,
        public User $user,
        public readonly int $chatId,
        public readonly ?array $message = null,
        public readonly ?array $callback = null,
        public readonly bool $isNewUser = false,
    ) {}

    public function locale(): string
    {
        return $this->user->locale ?? self::suggestLocale($this->user->telegram_language_code);
    }

    /** Telegram's language is only a suggestion until the member picks one. */
    public static function suggestLocale(?string $languageCode): string
    {
        $prefix = strtolower(substr((string) $languageCode, 0, 2));

        return in_array($prefix, config('lovmi.locales'), true) ? $prefix : config('lovmi.fallback_locale');
    }

    public function t(string $key, array $replace = []): string
    {
        return __('bot.'.$key, $replace, $this->locale());
    }

    public function text(): ?string
    {
        $text = $this->message['text'] ?? null;

        return is_string($text) ? trim($text) : null;
    }

    public function send(string $text, ?array $markup = null, array $extra = []): ?array
    {
        return $this->deliver(fn () => $this->tg->sendMessage($this->chatId, $text, $markup, $extra));
    }

    /** A profile card: its photo, or the default avatar when the profile has none (photos are optional). */
    public function sendCard(?string $fileId, string $caption, ?array $markup = null, array $extra = []): ?array
    {
        if ($fileId === null || $fileId === '') {
            return $this->deliver(fn () => app(DefaultAvatar::class)->send($this->tg, $this->chatId, $caption, $markup, $extra));
        }

        return $this->deliver(fn () => $this->tg->sendPhoto($this->chatId, $fileId, $caption, $markup, $extra));
    }

    /** Without a photo the message is sent as text (e.g. a sponsored card without an image). */
    public function sendPhoto(?string $fileId, ?string $caption = null, ?array $markup = null, array $extra = []): ?array
    {
        if ($fileId === null || $fileId === '') {
            return $this->send((string) $caption, $markup, array_intersect_key($extra, ['protect_content' => true]));
        }

        return $this->deliver(fn () => $this->tg->sendPhoto($this->chatId, $fileId, $caption, $markup, $extra));
    }

    public function sendAlbum(array $fileIds, array $extra = [], ?string $caption = null): void
    {
        $this->deliver(function () use ($fileIds, $extra, $caption) {
            if (count($fileIds) === 1) {
                return $this->tg->sendPhoto($this->chatId, $fileIds[0], $caption, null, $extra);
            }

            return (array) $this->tg->sendMediaGroup($this->chatId, $fileIds, $extra, $caption);
        });
    }

    /** Answers the callback query once so the client stops showing a spinner. */
    public function answer(?string $text = null, bool $alert = false): void
    {
        if ($this->callback === null || $this->callbackAnswered) {
            return;
        }
        $this->callbackAnswered = true;
        $this->tg->answerCallbackQuery((string) $this->callback['id'], $text, $alert);
    }

    public function callbackMessageId(): ?int
    {
        $id = $this->callback['message']['message_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /** Removes the inline keyboard from the message whose button was pressed. */
    public function removeButtons(): void
    {
        if ($id = $this->callbackMessageId()) {
            $this->tg->editReplyMarkup($this->chatId, $id);
        }
    }

    public function state(): ?ConversationState
    {
        if ($this->state === false) {
            $this->state = $this->user->conversationState()->first();
        }

        return $this->state;
    }

    public function setState(string $flow, string $step, array $data = []): ConversationState
    {
        return $this->state = ConversationState::query()->updateOrCreate(
            ['user_id' => $this->user->id],
            ['flow' => $flow, 'step' => $step, 'data' => $data],
        );
    }

    public function clearState(): void
    {
        $this->user->conversationState()->delete();
        $this->state = null;
    }

    private function deliver(callable $send): ?array
    {
        try {
            return $send();
        } catch (TelegramApiException $e) {
            if ($e->isRecipientUnavailable()) {
                $this->user->forceFill(['bot_blocked_at' => now()])->save();

                return null;
            }

            throw $e;
        }
    }
}
