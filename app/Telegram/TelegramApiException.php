<?php

namespace App\Telegram;

use RuntimeException;

class TelegramApiException extends RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly int $errorCode,
        public readonly string $description,
        public readonly ?int $retryAfter = null,
        public readonly bool $network = false,
    ) {
        parent::__construct("Telegram {$method} failed [{$errorCode}]: {$description}");
    }

    public function isRateLimited(): bool
    {
        return $this->errorCode === 429;
    }

    /** The recipient can no longer be reached: blocked the bot, deactivated, or chat gone. */
    public function isRecipientUnavailable(): bool
    {
        if ($this->errorCode === 403) {
            return true;
        }

        return $this->errorCode === 400 && str_contains(strtolower($this->description), 'chat not found');
    }

    public function isMessageNotModified(): bool
    {
        return $this->errorCode === 400 && str_contains(strtolower($this->description), 'not modified');
    }

    /** Stale callback query or message that can no longer be edited/deleted: safe to ignore. */
    public function isStaleInteraction(): bool
    {
        $description = strtolower($this->description);

        return $this->errorCode === 400 && (
            str_contains($description, 'query is too old')
            || str_contains($description, 'query id is invalid')
            || str_contains($description, 'message to edit not found')
            || str_contains($description, "message can't be edited")
            || str_contains($description, 'message to delete not found')
            || str_contains($description, "message can't be deleted")
            || str_contains($description, 'not modified')
        );
    }

    public function isConflict(): bool
    {
        return $this->errorCode === 409;
    }

    public function isRetryable(): bool
    {
        return $this->network || $this->errorCode === 429 || $this->errorCode >= 500;
    }
}
