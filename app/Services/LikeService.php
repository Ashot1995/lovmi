<?php

namespace App\Services;

use App\Exceptions\LikeLimitExceeded;
use App\Models\DailyLikeUsage;
use App\Models\Like;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Monetization\Membership;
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
        private readonly Membership $membership,
        private readonly Balances $balances,
        private readonly Features $features,
    ) {}

    /**
     * Likes a profile. Atomic: either the like, the consumed allowance and (if mutual) the match all
     * exist afterwards, or none of them do.
     *
     * Allowance order: Premium (no free counter, anti-spam ceiling) → the free 20 → purchased extra likes.
     */
    /**
     * @param  string|null  $message  💌 a personal message (already validated with ContentFilter::likeMessage):
     *                                shown to the recipient with the liker's profile, counted like any like
     */
    public function like(User $liker, User $target, ?string $message = null): LikeResult
    {
        return $this->run($liker, $target, false, $message);
    }

    /**
     * A Super Like: a like that is announced to the recipient and shown first in their received likes.
     * Uses Premium's included daily Super Likes first, then purchased ones. It does not use the
     * normal like allowance.
     */
    public function superLike(User $liker, User $target): LikeResult
    {
        return $this->run($liker, $target, true);
    }

    private function run(User $liker, User $target, bool $super, ?string $message = null): LikeResult
    {
        $limit = $this->allowance->limit();

        if ($liker->id === $target->id || $liker->identity_hash === null) {
            return new LikeResult(LikeResult::UNAVAILABLE, $this->allowance->remaining($liker), $limit);
        }

        try {
            $result = $this->attempt($liker, $target, $limit, $super, $message);
        } catch (LikeLimitExceeded) {
            // The guarded increment refused: the whole transaction, including the like, was rolled back.
            $result = new LikeResult(LikeResult::LIMIT_REACHED, 0, $limit);
        }

        if ($result->created()) {
            $this->metrics->increment('likes');
            $this->metrics->increment('likes_'.$result->source);
            if ($result->matchCreated) {
                $this->metrics->increment('matches');
            }
        } elseif ($result->status === LikeResult::LIMIT_REACHED) {
            $this->metrics->increment('like_limit_hits');
        }

        return $result;
    }

    private function attempt(User $liker, User $target, int $limit, bool $super, ?string $message): LikeResult
    {
        return DB::transaction(function () use ($liker, $target, $limit, $super, $message) {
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
            // Premium is read inside the transaction, so an expiry takes effect immediately.
            $premium = $this->membership->isPremium($liker);

            if ($super) {
                $source = $this->takeSuperLike($liker, $usage, $premium);
                if ($source === null) {
                    return new LikeResult(LikeResult::NO_SUPER_LIKES, $this->allowance->remaining($liker), $limit);
                }
            } elseif ($premium) {
                if (! $this->allowance->consumePremium($usage, app(Settings::class)->int('premium.daily_like_safety_cap'))) {
                    return new LikeResult(LikeResult::SAFETY_LIMIT, 0, $limit, unlimited: true);
                }
                $source = 'premium';
            } elseif ($this->allowance->hasRoom($usage)) {
                $this->allowance->consume($usage);
                $source = 'free';
            } elseif ($this->balances->debit($liker->identity_hash, 'extra_likes', 1, 'like')) {
                $this->allowance->countExtra($usage);
                $source = 'extra';
            } else {
                return new LikeResult(LikeResult::LIMIT_REACHED, 0, $limit);
            }

            $like = Like::query()->create([
                'liker_id' => $liker->id,
                'liked_id' => $target->id,
                'usage_date' => $usage->usage_date,
                'is_super' => $super,
                'message' => $message,
                'created_at' => now(),
            ]);

            $match = null;
            $reverse = Like::query()->where('liker_id', $target->id)->where('liked_id', $liker->id)->exists();
            if ($reverse) {
                $match = $this->matches->createForPair($liker->id, $target->id);
            }

            $this->referrals->markActivated($liker);

            if ($match?->wasRecentlyCreated) {
                // The match notification shows the personal message too, if there was one.
                $this->notifications->matchCreated($match);
            } elseif (! $reverse) {
                match (true) {
                    $super => $this->notifications->superLikeReceived($target, $like),
                    $message !== null => $this->notifications->likeMessageReceived($target, $like),
                    default => $this->notifications->likeReceived($target, $like),
                };
            }

            return new LikeResult(
                LikeResult::CREATED,
                $premium ? 0 : max(0, min($usage->quota, $limit) - $usage->used),
                $limit,
                $match,
                (bool) $match?->wasRecentlyCreated,
                unlimited: $premium,
                source: $super ? 'super' : $source,
            );
        });
    }

    /**
     * Included daily Super Likes (Premium, as the feature mode allows) first, then the purchased balance.
     * Purchased Super Likes stay usable whatever the switch says (purchase terms §4: they do not expire);
     * the switch controls sales and the included allowance only.
     */
    private function takeSuperLike(User $liker, DailyLikeUsage $usage, bool $premium): ?string
    {
        $mode = $this->features->mode('super_like');
        if ($premium && in_array($mode, ['premium', 'premium_purchase'], true)
            && $this->allowance->consumeSuper($usage, app(Settings::class)->int('premium.daily_super_likes'))) {
            return 'included';
        }
        if ($this->balances->debit($liker->identity_hash, 'super_likes', 1, 'super_like')) {
            return 'purchased';
        }

        return null;
    }
}
