<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\AccountDeletionRequest;
use App\Models\DatingMatch;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\FinancialAudit;
use App\Monetization\SubscriptionService;
use App\Telegram\TelegramClient;
use Illuminate\Support\Facades\DB;

/**
 * Permanent account deletion. Runs immediately and in one transaction.
 *
 * Erased: profile, photos references, preferences, consents, conversation state, likes, skips,
 * blocks, notifications, referral links, Telegram id and username.
 * Kept (see docs/PRIVACY.md): an anonymous user row so reports and moderation history about the
 * account stay consistent, the keyed identity hash for the abuse-prevention retention window, and
 * the daily like counter (keyed by that hash, so deleting cannot reset the limit).
 */
class AccountDeletionService
{
    public function __construct(private readonly MatchService $matches, private readonly Metrics $metrics) {}

    /**
     * @param  (callable(User): bool)|null  $stillEligible  re-evaluated on the locked row
     * @param  bool  $underage  the person declared they are under 18: the lock is written in the same
     *                          transaction (longer retention, carried over to any new account)
     * @param  bool  $endsRegistration  false when the system prunes an abandoned registration: the funnel
     *                                  keeps it as "abandoned" (the person stopped, they did not delete)
     */
    public function delete(User $user, ?callable $stillEligible = null, bool $underage = false, bool $endsRegistration = true): bool
    {
        if ($user->status === UserStatus::Deleted) {
            return false;
        }

        $deleted = DB::transaction(function () use ($user, $stillEligible, $underage) {
            // NO KEY UPDATE: concurrent FK inserts (likes, notifications) that take KEY SHARE on this row do not wait on it.
            $user = User::query()->lock('for no key update')->findOrFail($user->id);
            // Re-checked under the lock: a second delete, or an account that became active meanwhile.
            if ($user->status === UserStatus::Deleted || ($stillEligible !== null && ! $stillEligible($user))) {
                return false;
            }
            $wasRestricted = $user->isRestricted();
            if ($underage && $user->underage_locked_at === null) {
                $user->underage_locked_at = now();
            }

            DatingMatch::query()->where('status', 'active')
                ->where(fn ($query) => $query->where('user_low_id', $user->id)->orWhere('user_high_id', $user->id))
                ->get()->each(fn (DatingMatch $match) => $this->matches->end($match, null, 'deleted'));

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

            // Complimentary Premium is personal to the account and ends with it, in the same transaction
            // (paid time is kept per purchase terms §5 and comes back if the person registers again).
            Subscription::query()->where('identity_hash', $user->identity_hash)->where('source', 'complimentary')
                ->whereIn('status', ['active', 'cancelled'])->lockForUpdate()->get()
                ->each(function (Subscription $subscription): void {
                    $subscription->update(['status' => 'revoked', 'current_period_end' => now(), 'ended_at' => now()]);
                    app(FinancialAudit::class)->log('subscription.revoke', $subscription, ['reason' => 'account_deleted']);
                });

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
                'contact_consent_at' => null,
                'contact_method' => null,
                'contact_checked_at' => null,
                'last_skipped_user_id' => null,
                'last_skipped_at' => null,
                'suspended_until' => $wasRestricted ? $user->suspended_until : null,
                'deleted_at' => now(),
            ])->save();

            return true;
        });

        if ($deleted) {
            $this->metrics->increment('accounts_deleted');
            // A registration that was still running ends here (the funnel keeps the anonymous journey).
            if ($endsRegistration) {
                app(RegistrationTracker::class)->ended($user, $underage ? 'underage' : 'deleted');
            }
            $this->stopRenewals($user);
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
                    // Unused purchased balances end with the retention window. Payments stay (accounting),
                    // detached from the identity. Balances, orders and subscriptions are keyed by identity:
                    // when the same person has registered again, they belong to that live account and stay.
                    // Also when a later account of the same person is itself still inside its retention window.
                    $reRegistered = User::query()->where('identity_hash', $request->identity_hash)->where('id', '!=', $request->user_id)
                        ->where('status', '!=', 'deleted')->exists()
                        || AccountDeletionRequest::query()->where('identity_hash', $request->identity_hash)->where('id', '!=', $request->id)
                            ->where('purge_after', '>', now())->exists();
                    if (! $reRegistered) {
                        DB::table('balances')->where('identity_hash', $request->identity_hash)->delete();
                        DB::table('balance_ledger')->where('identity_hash', $request->identity_hash)->update(['identity_hash' => str_repeat('0', 64)]);
                        DB::table('payments')->where('identity_hash', $request->identity_hash)->update(['identity_hash' => null]);
                        DB::table('payment_orders')->where('identity_hash', $request->identity_hash)->update(['identity_hash' => null]);
                        DB::table('subscriptions')->where('identity_hash', $request->identity_hash)->update(['identity_hash' => str_repeat('0', 64), 'user_id' => null]);
                    }
                    // Cascades to moderation_actions, appeals, matches; account_deletion_requests.user_id is nulled.
                    User::query()->whereKey($request->user_id)->delete();
                }
                $request->update(['identity_hash' => null, 'user_id' => null]);
            });
        }

        return $expired->count();
    }

    /**
     * A deleted account must not keep being charged: auto-renewal of any Stars subscription is turned
     * off at Telegram (best effort; access already paid for runs to the end of its period and is
     * documented in the purchase terms). Payment records are kept for accounting (see PRIVACY.md).
     */
    private function stopRenewals(User $user): void
    {
        $this->stopRenewalsFor((string) $user->identity_hash);
    }

    /**
     * Also run by the scheduled payments task: retries renewals that could not be turned off at
     * deletion time (network or Telegram errors), for identities with no live account.
     */
    public function retryStoppingRenewals(): int
    {
        // Only subscriptions Telegram may still renew; least recently attempted first, so rows that keep
        // failing never crowd out the others.
        $hashes = Subscription::query()->where('source', 'stars')->where('auto_renew', true)
            ->whereIn('status', ['active', 'cancelled'])
            ->where('current_period_end', '>', now()->subHours((int) config('lovmi.monetization.renewal_grace_hours', 12)))
            ->orderBy('updated_at')
            ->whereNotExists(fn ($q) => $q->from('users')->whereColumn('users.identity_hash', 'subscriptions.identity_hash')->whereNotIn('users.status', ['deleted', 'banned']))
            ->limit(100)->pluck('identity_hash')->unique();
        foreach ($hashes as $hash) {
            $banned = User::query()->where('identity_hash', $hash)->where('status', 'banned')->exists();
            $this->stopRenewalsFor($hash, $banned ? 'banned' : 'account_deleted');
        }

        return $hashes->count();
    }

    /**
     * Turns off Telegram renewal of every Stars subscription of this person (account deleted or banned:
     * someone who cannot use Lovmi must not keep being charged). Failures are retried by the scheduler.
     */
    public function stopRenewalsFor(string $identityHash, string $by = 'account_deleted'): void
    {
        $subscriptions = Subscription::query()->where('identity_hash', $identityHash)
            ->where('source', 'stars')->where('auto_renew', true)->get();
        foreach ($subscriptions as $subscription) {
            $telegramUserId = Payment::query()->where('telegram_payment_charge_id', $subscription->telegram_payment_charge_id)->value('telegram_user_id');
            try {
                if ($telegramUserId) {
                    app(TelegramClient::class)->editUserStarSubscription((int) $telegramUserId, $subscription->telegram_payment_charge_id, true);
                }
                app(SubscriptionService::class)->markRenewal($subscription, false, $by);
            } catch (\Throwable $e) {
                $subscription->touch();
                report($e);
            }
        }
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
                    $count += $this->delete($user, $stillAbandoned, endsRegistration: false) ? 1 : 0;
                }
            });

        return $count;
    }
}
