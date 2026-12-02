<?php

namespace App\Services;

/** Server-side validation of member-written text. Returns a translation key suffix or null. */
class ContentFilter
{
    private const URL = '~(https?://|www\.|t\.me/|telegram\.me/|wa\.me/|\b[a-z0-9-]{2,}\.(com|net|org|ru|am|io|me|xyz|top|link|site|online|club|info|biz|app|co|cc|tv|ly|gg|de|uk|fr|ua|kz|ge|eu|pro|dev)\b)~iu';

    // "@handle", or "@ handle" with a space (5+ characters then, so "@ home" or "@ work" stay ordinary words).
    private const HANDLE = '~(^|[^\p{L}\p{N}_])@(?:[A-Za-z0-9_]{4,}|\s[A-Za-z0-9_]{5,})~u';

    // Nine or more digits separated by at most two characters each (runs of spaces count as one in the
    // normalised copy), so "099 123 456" is caught and "50 000 - 70 000" is not.
    private const PHONE = '~(\+?\d[\s().-]{0,2}){9,}~u';

    /** Cyrillic and Armenian letters that look like Latin ones (used to hide links and handles). */
    private const LOOKALIKES = [
        'а' => 'a', 'в' => 'b', 'е' => 'e', 'к' => 'k', 'м' => 'm', 'н' => 'h', 'о' => 'o', 'р' => 'p', 'с' => 'c',
        'т' => 't', 'у' => 'y', 'х' => 'x', 'і' => 'i', 'ј' => 'j', 'ѕ' => 's', 'А' => 'a', 'В' => 'b', 'Е' => 'e',
        'К' => 'k', 'М' => 'm', 'Н' => 'h', 'О' => 'o', 'Р' => 'p', 'С' => 'c', 'Т' => 't', 'Х' => 'x',
        'օ' => 'o', 'ս' => 'u', 'ց' => 'g', 'հ' => 'h', 'ո' => 'n', 'ե' => 'e', 'Օ' => 'o', 'Ս' => 'u',
    ];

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
        foreach ([$text, self::normalize($text)] as $candidate) {
            if (preg_match(self::URL, $candidate) || preg_match(self::HANDLE, $candidate) || preg_match(self::PHONE, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A detection copy of a text: invisible characters removed (zero-width spaces, joiners), full-width and
     * other compatibility forms folded (NFKC: ＠ → @, ０ → 0), keycap emoji turned into digits, lookalike
     * letters mapped to Latin, runs of spaces made single, and spaces removed only in a dotted name followed
     * by "/" ("t . me / x" → "t.me/x"): an ordinary ". " between sentences is left alone.
     */
    public static function normalize(string $text): string
    {
        $text = (string) preg_replace('~[\p{Cf}\x{FE0F}\x{20E3}]~u', '', $text);
        if (class_exists(\Normalizer::class)) {
            $text = (string) (\Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text);
        }
        $text = strtr($text, self::LOOKALIKES);

        $text = (string) preg_replace('~\s+~u', ' ', $text);

        return (string) preg_replace_callback('~[\w-]+(?:\s*\.\s*[\w-]+)+\s*/~u', fn (array $m) => (string) preg_replace('~\s+~u', '', $m[0]), $text);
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
        // Invisible characters must not split a blocked term.
        $lower = mb_strtolower((string) preg_replace('~\p{Cf}~u', '', $text));
        foreach ((array) config('lovmi.content.blocked_terms', []) as $term) {
            if (str_contains($lower, mb_strtolower($term))) {
                return true;
            }
        }

        return false;
    }
}
