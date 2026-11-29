<?php

namespace App\Enums;

enum InterestedIn: string
{
    case Men = 'men';
    case Women = 'women';
    case Everyone = 'everyone';

    /** Interest values of people who would want to see someone of the given gender. */
    public static function acceptingGender(Gender $gender): array
    {
        return match ($gender) {
            Gender::Man => [self::Men->value, self::Everyone->value],
            Gender::Woman => [self::Women->value, self::Everyone->value],
            Gender::NonBinary => [self::Everyone->value],
        };
    }
}
