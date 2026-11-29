<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;

/**
 * Laravel's emergency logger (used when a configured channel cannot be built) ignores the channel's
 * `tap` setting. This manager applies the same secret redaction to it, so a broken log channel never
 * writes unredacted records.
 */
class RedactingLogManager extends LogManager
{
    protected function createEmergencyLogger()
    {
        $logger = parent::createEmergencyLogger();
        if ($logger instanceof Logger) {
            (new RedactSecrets)($logger);
        }

        return $logger;
    }
}
