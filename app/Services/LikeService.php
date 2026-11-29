<?php

namespace App\Services;

use App\Exceptions\LikeLimitExceeded;
use App\Models\Like;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LikeService
{
    public function __construct(
        private readonly DailyLikeAllowance $allowance,
        private readonly MatchService $matches,
        private readonly BlockService $blocks,
        private readonly Eligibility $eligibility,
        private readonly NotificationService $notifications,
        private readonly ReferralService $referrals,
        private readonly Metrics $metrics,
    ) {}

    /**
     * Likes a profile. Atomic: either the like, the consumed allowance and (if mutual) the match all
     * exist afterwards, or none of them do.
     */
    public function like(User $liker, User $target): LikeResult
    {
        $limit = $this->allowance->limit();

        if ($liker->id === $target->id || $liker->identity_hash === null) {
            return new LikeResult(LikeResult::UNAVAILABLE, $this->allowance->remaining($liker), $limit);
        }

        try {
            $result = $this->attempt($liker, $target, $limit);
        } catch (LikeLimitExceeded) {
            // The guarded increment refused: the whole transaction, including the like, was rolled back.
            $result = new LikeResult(LikeResult::LIMIT_REACHED, 0, $limit);
        }

        if ($result->created()) {
            $this->metrics->increment('likes');
            if ($result->matchCreated) {
                $this->metrics->increment('matches');
            }
        } elseif ($result->status === LikeResult::LIMIT_REACHED) {
            $this->metrics->increment('like_limit_hits');
        }

        return $result;
    }

    private function attempt(User $liker, User $target, int $limit): LikeResult
    {
        return DB::transaction(function () use ($liker, $target, $limit) {
            // Serialises both directions of the pair so simultaneous mutual likes see each other.
            $this->matches->lockPair($liker->id, $target->id);

            // Re-read both members FOR SHARE (in id order): a concurrent deletion, ban or hide
            // commits first and is then seen here, instead of racing the like.
            $rows = User::query()->with('profile')->whereIn('id', [$liker->id, $target->id])->orderBy('id')->sharedLock()->get()->keyBy('id');
            $liker = $rows->get($liker->id);
            $target = $rows->get($target->id);
            if ($liker === null) {
                return new LikeResult(LikeResult::UNAVAILABLE, 0, $limit);
            }

            if (Like::query()->where('liker_id', $liker->id)->where('liked_id', $target?->id)->exists()) {
                return new LikeResult(LikeResult::DUPLICATE, $this->allowance->remaining($liker), $limit, $this->matches->between($liker->id, $target->id));
            }

            // The liker must be discoverable too: a held or rejected profile cannot create matches.
            if ($target === null
                || ! $this->eligibility->isDiscoverable($liker)
                || ! $this->eligibility->isDiscoverable($target)
                || $this->blocks->existsBetween($liker->id, $target->id)) {
                return new LikeResult(LikeResult::UNAVAILABLE, $this->allowance->remaining($liker), $limit);
            }

            // Serialises every like by this identity for the current allowance day.
            $usage = $this->allowance->lock($liker->identity_hash);
            if (! $this->allowance->hasRoom($usage)) {
                return new LikeResult(LikeResult::LIMIT_REACHED, 0, $limit);
            }

            $like = Like::query()->create([
                'liker_id' => $liker->id,
                'liked_id' => $target->id,
                'usage_date' => $usage->usage_date,
                'created_at' => now(),
            ]);
            $this->allowance->consume($usage);

            $match = null;
            $reverse = Like::query()->where('liker_id', $target->id)->where('liked_id', $liker->id)->exists();
            if ($reverse) {
                $match = $this->matches->createForPair($liker->id, $target->id);
            }

            $this->referrals->markActivated($liker);

            if ($match?->wasRecentlyCreated) {
                $this->notifications->matchCreated($match);
            } elseif (! $reverse) {
                $this->notifications->likeReceived($target, $like);
            }

            return new LikeResult(
                LikeResult::CREATED,
                max(0, min($usage->quota, $limit) - $usage->used),
                $limit,
                $match,
                (bool) $match?->wasRecentlyCreated,
            );
        });
    }
}
