<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Like;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class BlockService
{
    public function __construct(private readonly MatchService $matches, private readonly Metrics $metrics) {}

    public function existsBetween(int $a, int $b): bool
    {
        return Block::query()
            ->where(fn ($query) => $query->where('blocker_id', $a)->where('blocked_id', $b))
            ->orWhere(fn ($query) => $query->where('blocker_id', $b)->where('blocked_id', $a))
            ->exists();
    }

    /** Takes effect immediately: ends any match and hides pending likes in both directions. */
    public function block(User $blocker, User $blocked): bool
    {
        if ($blocker->id === $blocked->id) {
            return false;
        }

        $created = DB::transaction(function () use ($blocker, $blocked) {
            $this->matches->lockPair($blocker->id, $blocked->id);

            $inserted = DB::table('blocks')->insertOrIgnore([
                'blocker_id' => $blocker->id, 'blocked_id' => $blocked->id, 'created_at' => now(),
            ]);

            if ($match = $this->matches->between($blocker->id, $blocked->id)) {
                $this->matches->end($match, $blocker, 'block');
            }

            // Likes in both directions are withdrawn, so an unblock can never turn an old like into a
            // match. The daily allowance already spent on them is not refunded.
            Like::query()
                ->where(fn ($query) => $query
                    ->where(fn ($q) => $q->where('liker_id', $blocker->id)->where('liked_id', $blocked->id))
                    ->orWhere(fn ($q) => $q->where('liker_id', $blocked->id)->where('liked_id', $blocker->id)))
                ->delete();

            return $inserted === 1;
        });

        if ($created) {
            $this->metrics->increment('blocks');
        }

        return $created;
    }

    public function unblock(User $blocker, User $blocked): void
    {
        Block::query()->where('blocker_id', $blocker->id)->where('blocked_id', $blocked->id)->delete();
    }
}
