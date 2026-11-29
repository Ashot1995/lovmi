<?php

namespace App\Services;

use App\Models\DailyLikeUsage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The daily like counter. PostgreSQL is the only source of truth.
 *
 * There is nothing to "reset": the allowance day is derived from the clock on every request, so a
 * new day simply has no row yet. A stopped scheduler therefore cannot affect the limit.
 */
class DailyLikeAllowance
{
    public function __construct(private readonly Settings $settings) {}

    public function limit(): int
    {
        return $this->settings->dailyLikeLimit();
    }

    /** Current allowance day (Y-m-d) in the configured reset timezone. */
    public function today(): string
    {
        return CarbonImmutable::now((string) config('lovmi.likes.reset_timezone', 'UTC'))->toDateString();
    }

    public function used(User $user): int
    {
        if ($user->identity_hash === null) {
            return 0;
        }

        return (int) DailyLikeUsage::query()
            ->where('identity_hash', $user->identity_hash)
            ->where('usage_date', $this->today())
            ->value('used');
    }

    /** Uses the same rule as hasRoom(): the stricter of today's row quota and the current limit. */
    public function remaining(User $user): int
    {
        $limit = $this->limit();
        $row = $user->identity_hash === null ? null : DailyLikeUsage::query()
            ->where('identity_hash', $user->identity_hash)->where('usage_date', $this->today())->first(['used', 'quota']);

        return $row === null ? $limit : max(0, min($row->quota, $limit) - $row->used);
    }

    /**
     * Creates today's row if needed and locks it FOR UPDATE. Must run inside a transaction; every
     * like by the same identity then queues behind this lock, which is what makes the limit exact.
     */
    public function lock(string $identityHash): DailyLikeUsage
    {
        $day = $this->today();

        DB::statement(
            'INSERT INTO daily_like_usage (identity_hash, usage_date, used, quota, created_at, updated_at)
             VALUES (?, ?, 0, ?, now(), now()) ON CONFLICT (identity_hash, usage_date) DO NOTHING',
            [$identityHash, $day, $this->limit()],
        );

        return DailyLikeUsage::query()
            ->where('identity_hash', $identityHash)
            ->where('usage_date', $day)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function hasRoom(DailyLikeUsage $usage): bool
    {
        // The stricter of the row's quota and the current limit wins.
        return $usage->used < min($usage->quota, $this->limit());
    }

    /**
     * Atomic, guarded increment: even without the row lock the counter could never pass the quota,
     * and a lost update is impossible because the new value is computed in SQL.
     */
    public function consume(DailyLikeUsage $usage): void
    {
        $updated = DB::update(
            'UPDATE daily_like_usage SET used = used + 1, updated_at = now() WHERE id = ? AND used < LEAST(quota, ?)',
            [$usage->id, $this->limit()],
        );

        if ($updated !== 1) {
            throw new \App\Exceptions\LikeLimitExceeded;
        }

        $usage->used++;
        $usage->syncOriginalAttribute('used');
    }
}
