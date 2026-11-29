<?php

namespace App\Enums;

enum Gender: string
{
    case Man = 'man';
    case Woman = 'woman';
    case NonBinary = 'non_binary';

    /** Gender values a viewer with this interest wants to see. */
    public static function forInterest(InterestedIn $interest): array
    {
        return match ($interest) {
            InterestedIn::Men => [self::Man->value],
            InterestedIn::Women => [self::Woman->value],
            InterestedIn::Everyone => [self::Man->value, self::Woman->value, self::NonBinary->value],
        };
    }
}
