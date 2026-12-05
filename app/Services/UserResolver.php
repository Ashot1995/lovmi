<?php

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\BannedIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UserResolver
{
    public function __construct(private readonly IdentityHasher $hasher, private readonly ReferralService $referrals, private readonly Metrics $metrics) {}

    /**
     * Finds or creates the member for a Telegram "from" object.
     *
     * @return array{0: User, 1: bool} user and whether it was just created
     */
    public function resolve(array $from): array
    {
        $telegramId = (int) $from['id'];
        $username = isset($from['username']) && is_string($from['username']) ? mb_substr($from['username'], 0, 64) : null;
        $language = isset($from['language_code']) && is_string($from['language_code']) ? mb_substr($from['language_code'], 0, 16) : null;

        $user = User::query()->where('telegram_id', $telegramId)->first();
        $created = false;

        if ($user === null) {
            $hash = $this->hasher->hash($telegramId);
            try {
                $user = DB::transaction(fn () => $this->carryOver($this->createLocked($hash, fn () => User::query()->create([
                    'public_id' => Str::lower(Str::random(12)),
                    'telegram_id' => $telegramId,
                    'identity_hash' => $hash,
                    'telegram_username' => $username,
                    'telegram_language_code' => $language,
                    // A banned identity cannot come back by deleting the account and starting again.
                    'status' => BannedIdentity::query()->where('identity_hash', $hash)->exists() ? UserStatus::Banned : UserStatus::Registering,
                    'referral_code' => $this->referrals->newCode(),
                    'last_active_at' => now(),
                ]))));
                $created = true;
                $this->metrics->increment('users_created');
            } catch (UniqueConstraintViolationException $e) {
                // Only a concurrent first message from the same person is a benign race.
                if (! str_contains($e->getMessage(), 'users_telegram_id_unique')) {
                    throw $e;
                }
                $user = User::query()->where('telegram_id', $telegramId)->firstOrFail();
            }
        }

        if (! $created) {
            $changes = [];
            // Always refreshed for a returning member: the conditional write below doubles as a check
            // that the account was not deleted (e.g. pruned) after it was loaded.
            $wasAway = $user->last_active_at === null || $user->last_active_at->lt(now()->subMinutes(5));
            $changes['last_active_at'] = $wasAway ? now() : $user->last_active_at;
            if ($user->telegram_username !== $username) {
                $changes['telegram_username'] = $username;
                // Re-detected on next use (TelegramContact::check); a removed username is no longer a contact.
                $changes['contact_checked_at'] = null;
                if ($username === null && $user->contact_method === 'username') {
                    $changes['contact_method'] = null;
                }
                if ($username !== null) {
                    $changes['contact_method'] = 'username';
                }
            }
            if ($language !== null && $user->telegram_language_code !== $language) {
                $changes['telegram_language_code'] = $language;
            }
            if ($user->bot_blocked_at !== null) {
                $changes['bot_blocked_at'] = null;
            }
            $affected = User::query()->whereKey($user->id)->where('telegram_id', $telegramId)
                ->where('status', '!=', UserStatus::Deleted)->update($changes + ['updated_at' => now()]);
            if ($affected === 0) {
                // Deleted between the read and now: treat the person as new.
                return $this->resolve($from);
            }
            $user->forceFill($changes)->syncOriginal();
            if ($wasAway) {
                // Back after a re-engagement message or a like notification (admin panel → Re-engagement).
                app(Reengagement::class)->returned($user);
            }
        }

        return [$user, $created];
    }

    /**
     * Deleting an account must not shed what follows the person: an under-18 lock, a running
     * suspension, warnings, blocks other members placed on them, and open reports about them.
     * (Bans follow the identity through banned_identities; the like counter through its hash.)
     */
    /** The identity lock is taken before the row exists, and the ban status is read under it. */
    private function createLocked(string $hash, callable $create): User
    {
        IdentityLock::acquire($hash);
        $user = $create();
        if ($user->status !== UserStatus::Banned && BannedIdentity::query()->where('identity_hash', $hash)->exists()) {
            $user->forceFill(['status' => UserStatus::Banned])->save();
        }

        return $user;
    }

    private function carryOver(User $user): User
    {
        // FOR SHARE waits for an in-flight ban or purge of an earlier row (live row → deleted rows order).
        $previous = User::query()->where('identity_hash', $user->identity_hash)
            ->where('status', UserStatus::Deleted)->where('id', '!=', $user->id)->orderBy('id')->sharedLock()->get();

        if ($previous->isEmpty()) {
            return $user;
        }

        // Re-checked after the lock: a ban of an earlier account may have committed meanwhile.
        if ($user->status !== UserStatus::Banned && BannedIdentity::query()->where('identity_hash', $user->identity_hash)->exists()) {
            $user->forceFill(['status' => UserStatus::Banned])->save();
        }

        $ids = $previous->pluck('id');
        $changes = ['warnings_count' => (int) $previous->max('warnings_count')];

        if ($locked = $previous->whereNotNull('underage_locked_at')->min('underage_locked_at')) {
            $changes['underage_locked_at'] = $locked;
        }
        $until = $previous->max('suspended_until');
        if ($user->status !== UserStatus::Banned && $until !== null && $until->isFuture()) {
            $changes += ['status' => UserStatus::Suspended, 'suspended_until' => $until, 'restore_status' => UserStatus::Registering->value];
        }
        $user->forceFill($changes)->save();

        // Several earlier incarnations may be blocked/reported by the same person: copy once, then drop.
        DB::statement(
            'INSERT INTO blocks (blocker_id, blocked_id, created_at)
             SELECT DISTINCT ON (blocker_id) blocker_id, ?, created_at FROM blocks
             WHERE blocked_id = ANY(?::bigint[]) AND blocker_id <> ? ORDER BY blocker_id, created_at
             ON CONFLICT (blocker_id, blocked_id) DO NOTHING',
            [$user->id, '{'.$ids->implode(',').'}', $user->id],
        );
        DB::table('blocks')->whereIn('blocked_id', $ids)->delete();

        $open = DB::table('reports')->whereIn('reported_user_id', $ids)->whereIn('status', ['pending', 'in_review'])
            ->orderByDesc('priority')->orderBy('id')->get(['id', 'reporter_id']);
        $seen = [];
        foreach ($open as $report) {
            $key = $report->reporter_id ?? 'none-'.$report->id;
            if (isset($seen[$key])) {
                // Duplicate of a report the same person filed against another incarnation.
                DB::table('reports')->where('id', $report->id)->update(['status' => 'dismissed', 'resolution_note' => 'Merged: duplicate after re-registration.', 'resolved_at' => now(), 'updated_at' => now()]);

                continue;
            }
            $seen[$key] = true;
            DB::table('reports')->where('id', $report->id)->update(['reported_user_id' => $user->id, 'updated_at' => now()]);
        }

        return $user;
    }
}
