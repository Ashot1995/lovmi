<?php

namespace App\Telegram;

use App\Models\Profile;
use App\Support\Html;

/** Renders a profile exactly as other members see it. Never includes birth date, coordinates or ids. */
class ProfileCard
{
    public function caption(Profile $profile, string $locale, ?float $distanceKm = null, ?string $footer = null): string
    {
        $t = fn (string $key, array $replace = []) => __('bot.'.$key, $replace, $locale);

        $title = '<b>'.Html::e($profile->display_name).', '.$profile->age().'</b>';
        if ($profile->verified_at !== null) {
            $title .= ' '.$t('card.verified');
        }

        $place = [];
        if ($city = $profile->cityLabel($locale)) {
            $place[] = '📍 '.Html::e($city);
        }
        if ($distanceKm !== null) {
            $place[] = $distanceKm < 2 ? $t('card.distance_near') : $t('card.distance', ['km' => self::bucket($distanceKm)]);
        }

        $lines = [$title];
        if ($place !== []) {
            $lines[] = implode(' · ', $place);
        }
        $details = array_values(array_filter([
            $profile->intention ? '🎯 '.$t('attr.intention.'.$profile->intention) : null,
            $profile->height_cm ? '📏 '.$t('attr.height', ['cm' => (int) $profile->height_cm]) : null,
            ($profile->languages ?? []) !== [] ? '🗣 '.implode(', ', array_map(fn ($code) => $t('attr.language.'.$code), $profile->languages)) : null,
        ]));
        if ($details !== []) {
            $lines[] = implode(' · ', $details);
        }
        if (($profile->interests ?? []) !== []) {
            $lines[] = '✨ '.implode(', ', array_map(fn ($code) => $t('attr.interest.'.$code), $profile->interests));
        }
        if (filled($profile->bio)) {
            $lines[] = '';
            $lines[] = Html::e($profile->bio);
        }
        if ($footer !== null) {
            $lines[] = '';
            $lines[] = $footer;
        }

        return implode("\n", $lines);
    }

    /**
     * The caption within Telegram's 1024-character limit for photo captions: the description is shortened
     * (with "…") when the rest — e.g. a 💌 message in the footer — leaves too little room. Visible characters
     * are counted, as Telegram does after parsing the HTML.
     */
    public function fittedCaption(Profile $profile, string $locale, ?float $distanceKm = null, ?string $footer = null, int $limit = 1024): string
    {
        $caption = $this->caption($profile, $locale, $distanceKm, $footer);
        $visible = fn (string $html) => self::telegramLength(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
        if ($visible($caption) <= $limit || blank($profile->bio)) {
            return $caption;
        }
        $copy = clone $profile;
        $bio = (string) $profile->bio;
        // Shortened by UTF-16 units too (an emoji counts as two), with one unit for the "…".
        $over = $visible($caption) - $limit + 1;
        $copy->bio = null;
        $kept = '';
        foreach (mb_str_split($bio) as $char) {
            if (self::telegramLength($kept.$char) > self::telegramLength($bio) - $over) {
                break;
            }
            $kept .= $char;
        }
        $room = mb_strlen($kept);
        $copy->bio = $room > 0 ? mb_substr($bio, 0, $room).'…' : null;

        return $this->caption($copy, $locale, $distanceKm, $footer);
    }

    /** Telegram measures message and caption length in UTF-16 code units (an emoji is usually two). */
    public static function telegramLength(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Coarse distances (≤2, 3, 4, 5, 10, 15, 20 … km) so repeated views cannot pinpoint anyone. */
    public static function bucket(float $km): int
    {
        return match (true) {
            $km < 5 => (int) max(2, round($km)),
            $km < 10 => 5,
            default => (int) (5 * round($km / 5)),
        };
    }

    public function mainPhoto(Profile $profile): ?string
    {
        return $profile->photos->first()?->telegram_file_id;
    }

    /**
     * The photos other members see, in order: at most lovmi.profile.max_photos (older profiles may have more
     * stored; those are kept but not shown).
     *
     * @return list<string>
     */
    public function cardPhotos(Profile $profile): array
    {
        return $profile->photos->take((int) config('lovmi.profile.max_photos'))->pluck('telegram_file_id')->values()->all();
    }
}
