<?php

namespace App\Services;

/** Server-side validation of member-written text. Returns a translation key suffix or null. */
class ContentFilter
{
    private const URL = '~(https?://|www\.|t\.me/|telegram\.me/|wa\.me/|\b[a-z0-9-]{2,}\.(com|net|org|ru|am|io|me|xyz|top|link|site|online|club|info|biz|app|co|cc|tv|ly|gg)\b)~iu';

    private const HANDLE = '~(^|[^\p{L}\p{N}_])@[A-Za-z0-9_]{4,}~u';

    private const PHONE = '~(\+?\d[\s().-]{0,2}){9,}~';

    public function name(string $name): ?string
    {
        $length = mb_strlen($name);
        if ($length < (int) config('lovmi.profile.name_min') || $length > (int) config('lovmi.profile.name_max')) {
            return 'name_length';
        }
        // Letters (any script), spaces, hyphen, apostrophe and dot only.
        if (! preg_match("~^[\p{L}\p{M}][\p{L}\p{M} .'’-]*$~u", $name)) {
            return 'name_chars';
        }

        return $this->containsContact($name) || $this->containsBlockedTerm($name) ? 'name_chars' : null;
    }

    public function bio(string $bio): ?string
    {
        if (mb_strlen($bio) > (int) config('lovmi.profile.bio_max')) {
            return 'bio_length';
        }
        if ($this->containsContact($bio)) {
            return 'bio_links';
        }
        if ($this->containsBlockedTerm($bio) || $this->looksLikeSpam($bio)) {
            return 'bio_spam';
        }

        return null;
    }

    /**
     * 💌 A personal message sent with a like: short, no contact details (those are shared only after a mutual
     * match), no blocked terms, no spam.
     */
    public function likeMessage(string $text): ?string
    {
        $length = mb_strlen(trim($text));
        if ($length < 1 || $length > (int) config('lovmi.likes.message_max')) {
            return 'message_length';
        }
        if ($this->containsContact($text)) {
            return 'message_contact';
        }
        if ($this->containsBlockedTerm($text) || $this->looksLikeSpam($text)) {
            return 'message_spam';
        }

        return null;
    }

    public function containsContact(string $text): bool
    {
        return (bool) (preg_match(self::URL, $text) || preg_match(self::HANDLE, $text) || preg_match(self::PHONE, $text));
    }

    public function looksLikeSpam(string $text): bool
    {
        // The same character 12+ times in a row, or one word repeated 6+ times.
        if (preg_match('~(.)\1{11,}~u', $text)) {
            return true;
        }
        $words = array_count_values(preg_split('~\s+~u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return $words !== [] && max($words) >= 6 && mb_strlen($text) > 30;
    }

    private function containsBlockedTerm(string $text): bool
    {
        $lower = mb_strtolower($text);
        foreach ((array) config('lovmi.content.blocked_terms', []) as $term) {
            if (str_contains($lower, mb_strtolower($term))) {
                return true;
            }
        }

        return false;
    }
}
