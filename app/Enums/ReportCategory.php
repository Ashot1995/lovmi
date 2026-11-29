<?php

namespace App\Enums;

enum ReportCategory: string
{
    case Underage = 'underage';
    case Fake = 'fake';
    case Harassment = 'harassment';
    case Scam = 'scam';
    case Spam = 'spam';
    case Inappropriate = 'inappropriate';
    case Impersonation = 'impersonation';
    case Threat = 'threat';
    case Other = 'other';

    /** Higher is reviewed first. Suspected minors and threats lead the queue. */
    public function priority(): int
    {
        return match ($this) {
            self::Underage => 100,
            self::Threat => 90,
            self::Harassment => 70,
            self::Scam => 60,
            self::Inappropriate => 50,
            self::Impersonation => 40,
            self::Fake => 30,
            self::Spam => 20,
            self::Other => 10,
        };
    }
}
