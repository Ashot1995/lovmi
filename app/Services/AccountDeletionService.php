<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\AccountDeletionRequest;
use App\Models\ConversationMessage;
use App\Models\DatingMatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Permanent account deletion. Runs immediately and in one transaction.
 *
 * Erased: profile, photos references, preferences, consents, conversation state, likes, skips,
 * blocks, messages, notifications, referral links, Telegram id and username.
 * Kept (see docs/PRIVACY.md): an anonymous user row so reports and moderation history about the
 * account stay consistent, the keyed identity hash for the abuse-prevention retention window, and
 * the daily like counter (keyed by that hash, so deleting cannot reset the limit).
 */
class AccountDeletionService
{
    public function __construct(private readonly MatchService $matches, private readonly Metrics $metrics) {}

    /** @param  (callable(User): bool)|null  $stillEligible  re-evaluated on the locked row */
    public function delete(User $user, ?callable $stillEligible = null): bool
    {
        if ($user->status === UserStatus::Deleted) {
            return false;
        }

        $deleted = DB::transaction(function () use ($user, $stillEligible) {
            // NO KEY UPDATE: concurrent FK inserts (chat, notifications) that take KEY SHARE on this row do not wait on it.
            $user = User::query()->lock('for no key update')->findOrFail($user->id);
            // Re-checked under the lock: a second delete, or an account that became active meanwhile.
            if ($user->status === UserStatus::Deleted || ($stillEligible !== null && ! $stillEligible($user))) {
                return false;
            }
            $wasRestricted = $user->isRestricted();

            DatingMatch::query()->where('status', 'active')
                ->where(fn ($query) => $query->where('user_low_id', $user->id)->orWhere('user_high_id', $user->id))
                ->get()->each(fn (DatingMatch $match) => $this->matches->end($match, null, 'deleted'));

            ConversationMessage::query()->where('sender_id', $user->id)->delete();
            DB::table('contact_shares')->where('user_id', $user->id)->delete();
            DB::table('likes')->where('liker_id', $user->id)->orWhere('liked_id', $user->id)->delete();
            DB::table('profile_skips')->where('skipper_id', $user->id)->orWhere('skipped_id', $user->id)->delete();
            // Blocks the member placed are removed; blocks *on* the member stay so a re-registered
            // account inherits them (UserResolver::carryOver) until the retention purge.
            DB::table('blocks')->where('blocker_id', $user->id)->delete();
            DB::table('notifications')->where('user_id', $user->id)->delete();
            DB::table('referrals')->where('referred_user_id', $user->id)->orWhere('referrer_id', $user->id)->delete();
            DB::table('legal_consents')->where('user_id', $user->id)->delete();
            DB::table('appeals')->where('user_id', $user->id)->where('status', 'pending')->delete();
            // Reports the member filed lose their author; reports about the member are kept for the retention window.
            DB::table('reports')->where('reporter_id', $user->id)->update(['reporter_id' => null]);
            $user->conversationState()->delete();
            $user->notificationPreferences()->delete();
            $user->preferences()->delete();
            $user->profile()->delete(); // cascades to profile_photos

            AccountDeletionRequest::query()->create([
                'user_id' => $user->id,
                'identity_hash' => $user->identity_hash,
                'status' => 'completed',
                'requested_at' => now(),
                'completed_at' => now(),
                'purge_after' => now()->addDays((int) config($user->underage_locked_at
                    ? 'lovmi.retention.underage_lock_days' : 'lovmi.retention.deleted_account_days')),
            ]);

            $user->forceFill([
                // Suspension end, under-18 lock and warnings stay on this anonymous row and are
                // carried over if the same Telegram account registers again. Bans: banned_identities.
                'status' => UserStatus::Deleted,
                'restore_status' => null,
                'telegram_id' => null,
                'telegram_username' => null,
                'telegram_language_code' => null,
                'suspended_until' => $wasRestricted ? $user->suspended_until : null,
                'deleted_at' => now(),
            ])->save();

            return true;
        });

        if ($deleted) {
            $this->metrics->increment('accounts_deleted');
        }

        return $deleted;
    }

    /**
     * End of the retention window: the anonymous account row and everything still attached to it
     * (moderation history, appeals, reports about it, ended matches, blocks) are deleted, and the
     * identity hash is forgotten. Only an active ban (banned_identities) outlives this.
     */
    public function purgeExpired(): int
    {
        $expired = AccountDeletionRequest::query()->whereNotNull('identity_hash')->where('purge_after', '<', now())->get();

        foreach ($expired as $request) {
            DB::transaction(function () use ($request) {
                IdentityLock::acquire($request->identity_hash);
                // Same order as UserResolver::carryOver: the account row, then blocks, then reports.
                if ($request->user_id && User::query()->whereKey($request->user_id)->where('status', 'deleted')->lockForUpdate()->exists()) {
                    DB::table('blocks')->where('blocked_id', $request->user_id)->delete();
                    DB::table('reports')->where('reported_user_id', $request->user_id)->delete();
                    // Cascades to moderation_actions, appeals, matches; account_deletion_requests.user_id is nulled.
                    User::query()->whereKey($request->user_id)->delete();
                }
                $request->update(['identity_hash' => null, 'user_id' => null]);
            });
        }

        return $expired->count();
    }

    /** Registrations abandoned before publishing are removed like a deletion request. */
    public function pruneAbandonedRegistrations(int $days): int
    {
        $count = 0;
        User::query()->where('status', UserStatus::Registering)->whereNull('registered_at')
            ->where('last_active_at', '<', now()->subDays($days))
            ->chunkById(200, function ($users) use (&$count, $days) {
                foreach ($users as $user) {
                    $stillAbandoned = fn (User $locked) => $locked->status === UserStatus::Registering
                        && $locked->registered_at === null && $locked->last_active_at?->lt(now()->subDays($days));
                    $count += $this->delete($user, $stillAbandoned) ? 1 : 0;
                }
            });

        return $count;
    }
}
