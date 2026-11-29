<?php

namespace App\Support;

class Html
{
    /** Escapes text for Telegram's HTML parse mode. */
    public static function e(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
