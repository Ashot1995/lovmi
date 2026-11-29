<?php

namespace App\Services;

use App\Enums\AppealStatus;
use App\Enums\ModerationActionType;
use App\Enums\ModerationStatus;
use App\Enums\ReportStatus;
use App\Enums\UserStatus;
use App\Exceptions\ModerationNotAllowed;
use App\Models\AdminUser;
use App\Models\Appeal;
use App\Models\BannedIdentity;
use App\Models\ModerationAction;
use App\Models\Profile;
use App\Models\ProfilePhoto;
use App\Models\Report;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Every moderation decision: recorded, audited and announced to the member. No silent restrictions.
 * State transitions re-read the member row FOR UPDATE, so concurrent decisions cannot interleave.
 */
class ModerationService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    public function note(User $user, AdminUser $admin, string $note): ModerationAction
    {
        return $this->record($user, $admin, ModerationActionType::Note, $note);
    }

    public function warn(User $user, AdminUser $admin, string $reason, ?Report $report = null): ModerationAction
    {
        return $this->then($user, fn () => DB::transaction(function () use ($user, $admin, $reason, $report) {
            $user = $this->lock($user);
            $user->increment('warnings_count');
            $action = $this->record($user, $admin, ModerationActionType::Warning, $reason, null, $report);
            $this->notifications->moderation($user, 'warning', (string) $action->id, ['reason' => $reason]);

            return $action;
        }));
    }

    public function suspend(User $user, AdminUser $admin, CarbonInterface $until, string $reason, ?Report $report = null): ?ModerationAction
    {
        if ($until->isPast()) {
            return null;
        }

        return $this->then($user, fn () => DB::transaction(function () use ($user, $admin, $until, $reason, $report) {
            $user = $this->lock($user);
            if (in_array($user->status, [UserStatus::Banned, UserStatus::Deleted], true)) {
                return null;
            }

            $user->forceFill([
                'restore_status' => $this->restoreStatusFor($user),
                'status' => UserStatus::Suspended,
                'suspended_until' => $until,
            ])->save();
            $user->conversationState()->delete();
            $action = $this->record($user, $admin, ModerationActionType::Suspend, $reason, $until, $report);
            $this->notifications->moderation($user, 'suspended', (string) $action->id, ['reason' => $reason, 'until' => $until->utc()->format('Y-m-d H:i').' UTC']);

            return $action;
        }));
    }

    /**
     * Bans the member. For an account that was already deleted, the identity is still banned while
     * its hash is retained, so a reported person cannot escape review by deleting first.
     */
    public function ban(User $user, AdminUser $admin, string $reason, ?Report $report = null): ?ModerationAction
    {
        $action = $this->banTransaction($user, $admin, $reason, $report);
        // After the commit: a banned person must not keep being charged for Premium they cannot use.
        if ($action !== null && $user->identity_hash) {
            app(AccountDeletionService::class)->stopRenewalsFor($user->identity_hash, 'banned');
        }

        return $action;
    }

    private function banTransaction(User $user, AdminUser $admin, string $reason, ?Report $report): ?ModerationAction
    {
        return $this->then($user, fn () => DB::transaction(function () use ($user, $admin, $reason, $report) {
            // The identity lock serialises this with a concurrent re-registration (UserResolver), so a
            // new account cannot slip in unseen; then live rows, then the deleted row.
            IdentityLock::acquire($user->identity_hash);
            $live = $user->status === UserStatus::Deleted && $user->identity_hash
                ? User::query()->where('identity_hash', $user->identity_hash)->where('id', '!=', $user->id)
                    ->where('status', '!=', UserStatus::Deleted)->orderBy('id')->lock('for no key update')->get()
                : collect();
            $user = $this->lock($user);
            if ($user->status === UserStatus::Banned) {
                return null; // double submission
            }
            if ($user->status === UserStatus::Deleted && ($user->identity_hash === null
                || BannedIdentity::query()->where('identity_hash', $user->identity_hash)->exists())) {
                return null; // nothing to ban, or already banned
            }

            if ($user->status !== UserStatus::Deleted) {
                $user->forceFill([
                    'restore_status' => $this->restoreStatusFor($user),
                    'status' => UserStatus::Banned,
                    'suspended_until' => null,
                ])->save();
                $user->conversationState()->delete();
            }
            if ($user->identity_hash) {
                BannedIdentity::query()->updateOrCreate(['identity_hash' => $user->identity_hash], ['reason' => mb_substr($reason, 0, 500), 'created_at' => now()]);
            }
            $action = $this->record($user, $admin, ModerationActionType::Ban, $reason, null, $report);
            // Banning a deleted row bans the person: an account they opened again is banned too.
            if ($user->status === UserStatus::Deleted && $user->identity_hash) {
                foreach ($live->reject(fn (User $other) => $other->status === UserStatus::Banned) as $other) {
                    $other->forceFill(['restore_status' => $this->restoreStatusFor($other), 'status' => UserStatus::Banned, 'suspended_until' => null])->save();
                    $other->conversationState()->delete();
                    $otherAction = $this->record($other, $admin, ModerationActionType::Ban, $reason, null, $report);
                    $this->notifications->moderation($other, 'banned', (string) $otherAction->id, ['reason' => $reason]);
                }
            }
            if ($user->status !== UserStatus::Deleted) {
                $this->notifications->moderation($user, 'banned', (string) $action->id, ['reason' => $reason]);
            }

            return $action;
        }));
    }

    public function restore(User $user, ?AdminUser $admin, string $reason): ?ModerationAction
    {
        return $this->then($user, fn () => DB::transaction(function () use ($user, $admin, $reason) {
            $user = $this->lock($user);
            if (! $user->isRestricted()) {
                return null;
            }
            $this->lift($user);
            $action = $this->record($user, $admin, ModerationActionType::Restore, $reason);
            $this->notifications->moderation($user, 'restored', (string) $action->id);

            return $action;
        }));
    }

    /** Ends a suspension whose time has passed. Called lazily on the member's next update and by the scheduler. */
    public function expireSuspension(User $user): bool
    {
        if ($user->status !== UserStatus::Suspended || $user->suspended_until === null || $user->suspended_until->isFuture()) {
            return false;
        }

        return $this->then($user, fn () => DB::transaction(function () use ($user) {
            $user = $this->lock($user);
            if ($user->status !== UserStatus::Suspended || $user->suspended_until === null || $user->suspended_until->isFuture()) {
                return false;
            }
            $this->lift($user);
            $action = $this->record($user, null, ModerationActionType::Restore, 'Suspension expired.');
            $this->notifications->moderation($user, 'restored', (string) $action->id);

            return true;
        }));
    }

    /** For a mistaken under-18 declaration, after the person has shown they are an adult. */
    public function liftUnderageLock(User $user, AdminUser $admin, string $reason): ?ModerationAction
    {
        return $this->then($user, fn () => DB::transaction(function () use ($user, $admin, $reason) {
            $user = $this->lock($user);
            if ($user->underage_locked_at === null || $user->status === UserStatus::Deleted) {
                return null;
            }
            $user->forceFill(['underage_locked_at' => null])->save();
            // Earlier deleted incarnations must not hand the lock back on the next re-registration.
            $this->clearOnEarlierRows($user, ['underage_locked_at' => null]);
            $action = $this->record($user, $admin, ModerationActionType::Restore, 'Under-18 lock lifted: '.$reason);
            $this->notifications->moderation($user, 'underage_lifted', (string) $action->id);

            return $action;
        }));
    }

    public function approveProfile(Profile $profile, AdminUser $admin): void
    {
        $this->then($profile, fn () => DB::transaction(function () use ($profile, $admin) {
            $this->lock($profile->user);
            $profile = Profile::query()->lockForUpdate()->findOrFail($profile->id);
            if (! $profile->photos()->exists()) {
                throw new ModerationNotAllowed('A profile without photos cannot be approved.');
            }
            $wasHidden = in_array($profile->moderation_status, [ModerationStatus::Rejected, ModerationStatus::Held, ModerationStatus::Resubmitted], true);
            $profile->update(['moderation_status' => ModerationStatus::Approved, 'moderation_note' => null, 'review_requested_at' => null]);
            $action = $this->record($profile->user, $admin, ModerationActionType::ProfileApprove, null);
            if ($wasHidden) {
                $this->notifications->moderation($profile->user, 'profile_approved', (string) $action->id);
            }
        }));
    }

    public function rejectProfile(Profile $profile, AdminUser $admin, string $reason): void
    {
        $this->then($profile, fn () => DB::transaction(function () use ($profile, $admin, $reason) {
            $this->lock($profile->user);
            $profile = Profile::query()->lockForUpdate()->findOrFail($profile->id);
            $profile->update(['moderation_status' => ModerationStatus::Rejected, 'moderation_note' => mb_substr($reason, 0, 500), 'review_requested_at' => null]);
            $action = $this->record($profile->user, $admin, ModerationActionType::ProfileReject, $reason);
            $this->notifications->moderation($profile->user, 'profile_rejected', (string) $action->id, ['reason' => $reason]);
        }));
    }

    /**
     * Removes one photo. The last photo of a profile cannot be removed (a published profile always
     * has a main photo); reject the profile instead, which hides it and asks the member to fix it.
     */
    public function removePhoto(ProfilePhoto $photo, AdminUser $admin, string $reason): void
    {
        DB::transaction(function () use ($photo, $admin, $reason) {
            $owner = Profile::query()->findOrFail($photo->profile_id)->user;
            $this->lock($owner);
            $profile = Profile::query()->lockForUpdate()->findOrFail($photo->profile_id);
            // Re-selected under the lock: the member may have removed it meanwhile.
            $photo = $profile->photos()->whereKey($photo->id)->first();
            if ($photo === null) {
                throw new ModerationNotAllowed('This photo no longer exists.');
            }
            $remaining = $profile->photos()->get()->values();
            if ($remaining->count() <= 1) {
                throw new ModerationNotAllowed('This is the only photo. Reject the profile instead.');
            }
            $photo->delete();
            foreach ($profile->photos()->get()->values() as $position => $other) {
                ProfilePhoto::query()->whereKey($other->id)->update(['position' => $position]);
            }
            $profile->update(['photos_count' => $remaining->count() - 1]);
            $action = $this->record($profile->user, $admin, ModerationActionType::PhotoRemove, $reason);
            $this->notifications->moderation($profile->user, 'photo_removed', (string) $action->id, ['reason' => $reason]);
        });
    }

    public function assignReport(Report $report, AdminUser $admin): void
    {
        $report->update(['assigned_admin_id' => $admin->id, 'status' => ReportStatus::InReview]);
        $this->audit->log('report.assign', $report, [], $admin->id);
    }

    public function closeReport(Report $report, AdminUser $admin, ReportStatus $status, ?string $note): void
    {
        $report->update([
            'status' => $status, 'resolved_by_id' => $admin->id, 'resolved_at' => now(),
            'resolution_note' => $note === null ? null : mb_substr($note, 0, 2000),
        ]);
        $this->audit->log('report.'.$status->value, $report, [], $admin->id);
    }

    /** Accepting lifts every restriction the appeal can be about: account and profile. */
    public function decideAppeal(Appeal $appeal, AdminUser $admin, bool $accept, ?string $note): void
    {
        $this->then($appeal, fn () => DB::transaction(function () use ($appeal, $admin, $accept, $note) {
            // Member row first, then the appeal: the same order as account deletion.
            $this->lock($appeal->user);
            $appeal = Appeal::query()->lockForUpdate()->find($appeal->id);
            if ($appeal === null || $appeal->status !== AppealStatus::Pending) {
                return;
            }

            $appeal->update([
                'status' => $accept ? AppealStatus::Accepted : AppealStatus::Rejected,
                'reviewed_by_id' => $admin->id, 'reviewed_at' => now(), 'decision_note' => $note,
            ]);
            $user = $this->lock($appeal->user);
            $this->audit->log('appeal.'.($accept ? 'accept' : 'reject'), $appeal, [], $admin->id);

            if (! $accept) {
                $this->notifications->moderation($user, 'appeal_rejected', 'appeal'.$appeal->id, ['reason' => (string) $note]);

                return;
            }

            if ($user->isRestricted()) {
                $this->lift($user);
                $this->record($user, $admin, ModerationActionType::Restore, 'Appeal accepted.');
            }
            $profile = $user->profile()->first();
            if ($profile && in_array($profile->moderation_status, [ModerationStatus::Rejected, ModerationStatus::Held, ModerationStatus::Resubmitted], true) && $profile->photos()->exists()) {
                $profile->update(['moderation_status' => ModerationStatus::Approved, 'moderation_note' => null, 'review_requested_at' => null]);
                $this->record($user, $admin, ModerationActionType::ProfileApprove, 'Appeal accepted.');
            }
            $this->notifications->moderation($user, 'appeal_accepted', 'appeal'.$appeal->id, ['reason' => (string) $note]);
        }));
        $appeal->user?->refresh();
    }

    /** The status a member goes back to when a restriction ends: what they had chosen before it. */
    private function restoreStatusFor(User $user): string
    {
        if ($user->isRestricted()) {
            return $user->restore_status ?? UserStatus::Active->value;
        }

        return in_array($user->status, [UserStatus::Hidden, UserStatus::Registering], true) ? $user->status->value : UserStatus::Active->value;
    }

    private function lift(User $user): void
    {
        $complete = (bool) $user->profile()->value('is_complete');
        $status = UserStatus::tryFrom((string) $user->restore_status) ?? UserStatus::Active;
        if (! $complete) {
            $status = UserStatus::Registering;
        } elseif ($status === UserStatus::Registering) {
            $status = UserStatus::Active;
        }

        $wasBanned = $user->status === UserStatus::Banned;
        $user->forceFill(['status' => $status, 'suspended_until' => null, 'restore_status' => null])->save();
        $this->clearOnEarlierRows($user, ['suspended_until' => null]);
        // A flow started while restricted (e.g. an appeal draft) must not swallow the next message.
        $user->conversationState()->delete();
        // Only lifting a ban removes the identity ban; a suspension ending must never do it.
        if ($wasBanned && $user->identity_hash) {
            BannedIdentity::query()->where('identity_hash', $user->identity_hash)->delete();
        }
    }

    /**
     * Runs a transition, then reloads the caller's model: transitions work on a row re-read under
     * lock, and the caller (e.g. an admin page) must see the result.
     *
     * @template T
     *
     * @param  callable(): T  $transition
     * @return T
     */
    private function then(Model $model, callable $transition): mixed
    {
        $result = $transition();
        if ($model->exists) {
            $model->refresh();
        }

        return $result;
    }

    /** Applies a lifted restriction to the person's earlier, deleted accounts too (see UserResolver::carryOver). */
    private function clearOnEarlierRows(User $user, array $changes): void
    {
        if ($user->identity_hash !== null) {
            User::query()->where('identity_hash', $user->identity_hash)->where('id', '!=', $user->id)
                ->where('status', UserStatus::Deleted)->update($changes);
        }
    }

    /** Identity lock first (see IdentityLock), then the member row. */
    private function lock(User $user): User
    {
        IdentityLock::acquire($user->identity_hash ?? User::query()->whereKey($user->id)->value('identity_hash'));

        return User::query()->lock('for no key update')->findOrFail($user->id);
    }

    private function record(User $user, ?AdminUser $admin, ModerationActionType $type, ?string $reason, ?CarbonInterface $expires = null, ?Report $report = null): ModerationAction
    {
        $action = ModerationAction::query()->create([
            'user_id' => $user->id,
            'admin_user_id' => $admin?->id,
            'report_id' => $report?->id,
            'action' => $type,
            'reason' => $reason,
            'expires_at' => $expires,
            'created_at' => now(),
        ]);
        $this->audit->log('moderation.'.$type->value, $user, ['action_id' => $action->id, 'report_id' => $report?->id, 'system' => $admin === null], $admin?->id);

        return $action;
    }
}
