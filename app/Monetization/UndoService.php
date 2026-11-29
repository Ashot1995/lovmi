<?php

namespace App\Monetization;

use App\Models\Like;
use App\Models\Report;
use App\Models\User;
use App\Services\BlockService;
use App\Services\DailyLikeAllowance;
use App\Services\Eligibility;
use App\Services\MatchService;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;

/** "Undo last skip": brings back the most recently skipped profile, within limits. */
class UndoService
{
    public function __construct(
        private readonly Features $features,
        private readonly DailyLikeAllowance $allowance,
        private readonly Eligibility $eligibility,
        private readonly BlockService $blocks,
        private readonly MatchService $matches,
        private readonly Settings $settings,
    ) {}

    /** Whether an Undo button should be offered right now. */
    public function available(User $viewer): bool
    {
        return $viewer->last_skipped_user_id !== null
            && $viewer->last_skipped_at?->gt(now()->subMinutes($this->settings->int('undo.window_minutes')))
            && $this->features->includedFor('undo_skip', $viewer);
    }

    /**
     * @return array{0: string, 1: User|null} status: ok, disabled, not_allowed, nothing, limit, unavailable
     */
    public function undo(User $viewer): array
    {
        // Switched off for everyone: not a Premium upsell.
        if ($this->features->mode('undo_skip') === 'disabled') {
            return ['disabled', null];
        }
        if (! $this->features->includedFor('undo_skip', $viewer)) {
            return ['not_allowed', null];
        }

        return DB::transaction(function () use ($viewer) {
            // One undo at a time per member; the row also carries the "last skipped" pointer.
            $viewer = User::query()->lock('for no key update')->findOrFail($viewer->id);
            $targetId = $viewer->last_skipped_user_id;
            if ($targetId === null || ! $viewer->last_skipped_at?->gt(now()->subMinutes($this->settings->int('undo.window_minutes')))) {
                return ['nothing', null];
            }

            $usage = $this->allowance->lockToday($viewer);
            $limit = $this->settings->int('undo.daily_limit');
            if (DB::update('UPDATE daily_like_usage SET undo_used = undo_used + 1 WHERE id = ? AND undo_used < ?', [$usage->id, $limit]) !== 1) {
                return ['limit', null];
            }

            // The pointer is consumed either way: an undo never repeats.
            $viewer->forceFill(['last_skipped_user_id' => null, 'last_skipped_at' => null])->save();

            $target = User::query()->with('profile')->find($targetId);
            if ($target === null || ! $this->eligibility->isDiscoverable($target)
                || $this->blocks->existsBetween($viewer->id, $target->id)
                || $this->matches->between($viewer->id, $target->id) !== null
                || Like::query()->where('liker_id', $viewer->id)->where('liked_id', $target->id)->exists()
                // A profile the member reported is never offered to them again.
                || Report::query()->where('reporter_id', $viewer->id)->where('reported_user_id', $target->id)->exists()) {
                // Not counted against the daily limit when there was nothing to bring back.
                DB::update('UPDATE daily_like_usage SET undo_used = undo_used - 1 WHERE id = ? AND undo_used > 0', [$usage->id]);

                return ['unavailable', null];
            }

            DB::table('profile_skips')->where('skipper_id', $viewer->id)->where('skipped_id', $target->id)->delete();

            return ['ok', $target];
        });
    }
}
