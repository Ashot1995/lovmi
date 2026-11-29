<?php

namespace App\Services;

use App\Models\DatingMatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MatchService
{
    /** Transaction-scoped advisory lock on the canonical pair. */
    public function lockPair(int $a, int $b): void
    {
        [$low, $high] = $a < $b ? [$a, $b] : [$b, $a];
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["lovmi:pair:{$low}:{$high}"]);
    }

    public function between(int $a, int $b): ?DatingMatch
    {
        [$low, $high] = $a < $b ? [$a, $b] : [$b, $a];

        return DatingMatch::query()->where('user_low_id', $low)->where('user_high_id', $high)->first();
    }

    /**
     * Creates the single match row for a pair. The unique constraint on the canonical pair is the
     * final guarantee; ON CONFLICT makes a repeat call a no-op. An ended match is never reopened.
     */
    public function createForPair(int $a, int $b): DatingMatch
    {
        [$low, $high] = $a < $b ? [$a, $b] : [$b, $a];

        $inserted = DB::table('matches')->insertOrIgnore([
            'public_id' => Str::lower(Str::random(12)),
            'user_low_id' => $low,
            'user_high_id' => $high,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $match = DatingMatch::query()->where('user_low_id', $low)->where('user_high_id', $high)->firstOrFail();
        $match->wasRecentlyCreated = $inserted === 1;

        return $match;
    }

    /** @return Builder<DatingMatch> */
    public function activeFor(User $user): Builder
    {
        return DatingMatch::query()
            ->where('status', 'active')
            ->where(fn (Builder $query) => $query->where('user_low_id', $user->id)->orWhere('user_high_id', $user->id))
            ->whereRaw(
                "EXISTS (SELECT 1 FROM users o JOIN profiles op ON op.user_id = o.id
                         WHERE o.id = CASE WHEN matches.user_low_id = ? THEN matches.user_high_id ELSE matches.user_low_id END
                           AND o.status IN ('active','hidden') AND op.is_complete)",
                [$user->id],
            );
    }

    /** Resolves a match by its public id, but only for one of its two members. */
    public function findFor(User $user, string $publicId): ?DatingMatch
    {
        return $this->activeFor($user)->where('public_id', $publicId)->first();
    }

    public function end(DatingMatch $match, ?User $by, string $reason): void
    {
        DB::transaction(function () use ($match, $by, $reason) {
            $match = DatingMatch::query()->lockForUpdate()->find($match->id);
            if ($match === null || $match->status !== 'active') {
                return;
            }

            $match->update(['status' => 'ended', 'ended_by_id' => $by?->id, 'ended_reason' => $reason, 'ended_at' => now()]);
        });
    }

    /**
     * The other member of an active match, if the viewer may see them (and their Telegram contact)
     * right now: both still members, no block either way, partner not restricted or deleted.
     */
    public function partnerFor(User $viewer, DatingMatch $match): ?User
    {
        if (! $viewer->isMember() || $match->status !== 'active' || ! $match->involves($viewer)) {
            return null;
        }
        $partner = User::query()->with('profile')->find($match->otherUserId($viewer));
        if ($partner === null || ! app(Eligibility::class)->isReachable($partner)
            || app(BlockService::class)->existsBetween($viewer->id, $partner->id)) {
            return null;
        }

        return $partner;
    }
}
