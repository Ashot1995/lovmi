<?php

namespace App\Support;

/** Fixed catalogues for the optional profile attributes (labels: lang/{locale}/bot.php, key attr). */
final class ProfileAttributes
{
    public const INTENTIONS = ['serious', 'casual', 'friendship', 'open'];

    public const LANGUAGES = ['hy', 'ru', 'en', 'fr', 'de', 'es', 'it', 'fa'];

    public const INTERESTS = ['travel', 'music', 'sport', 'movies', 'books', 'food', 'art', 'nature',
        'tech', 'games', 'dance', 'fitness', 'photography', 'pets', 'fashion', 'volunteering'];

    public const MAX_INTERESTS = 5;

    public const HEIGHT_MIN = 120;

    public const HEIGHT_MAX = 230;

    /** Keeps only known codes, unique, in catalogue order. */
    public static function clean(array $values, array $catalogue, ?int $max = null): array
    {
        $values = array_values(array_intersect($catalogue, array_unique(array_filter($values, 'is_string'))));

        return $max === null ? $values : array_slice($values, 0, $max);
    }
}
