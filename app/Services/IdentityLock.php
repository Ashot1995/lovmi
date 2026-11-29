<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Transaction-scoped lock on one person (identity hash), across all their accounts. Taken FIRST
 * by every path that reads or changes restrictions across a person's accounts — bans, lifts,
 * re-registration carry-over, retention purge — so those paths serialise without row-order cycles.
 */
class IdentityLock
{
    public static function acquire(?string $identityHash): void
    {
        if ($identityHash !== null && $identityHash !== '') {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['lovmi:identity:'.$identityHash]);
        }
    }
}
