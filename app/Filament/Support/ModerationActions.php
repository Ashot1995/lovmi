<?php

namespace App\Filament\Support;

use App\Enums\ModerationStatus;
use App\Enums\ReportStatus;
use App\Enums\UserStatus;
use App\Exceptions\ModerationNotAllowed;
use App\Filament\Resources\Members\MemberResource;
use App\Models\BannedIdentity;
use App\Models\Profile;
use App\Models\ProfilePhoto;
use App\Models\Report;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\AuditLogger;
use App\Services\ModerationService;
use App\Support\Html;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Every moderation button in the panel is built here, so each one has the same three guarantees:
 * it is hidden without the permission, it refuses to mount without the permission, and the handler
 * re-checks the permission before calling ModerationService (the only place statuses change).
 *
 * The record may be a User, a Report (acts on the reported member and then resolves the report)
 * or a Profile (acts on its owner).
 */
class ModerationActions
{
    public const SUSPEND_DAYS = [1 => '1 day', 3 => '3 days', 7 => '7 days', 30 => '30 days'];

    public static function note(): Action
    {
        return self::make('note', 'Add note', ['users.note'], 'gray', Heroicon::OutlinedPencilSquare)
            ->modalDescription('Internal note. The member is not notified.')
            ->schema([static::reason('Note')])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require('users.note');
                app(ModerationService::class)->note(static::member($record), $admin, $data['reason']);
                self::done('Note added.');
            });
    }

    public static function warn(): Action
    {
        return self::make('warn', 'Warn', ['users.warn'], 'warning', Heroicon::OutlinedExclamationTriangle)
            ->visible(fn (Model $record): bool => self::allowed($record, ['users.warn']) && static::member($record)?->status !== UserStatus::Deleted)
            ->modalDescription('The member receives the warning and the reason.')
            ->schema([static::reason()])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require(...self::permissions($record, ['users.warn']));
                $report = self::report($record);
                app(ModerationService::class)->warn(static::member($record), $admin, $data['reason'], $report);
                self::resolve($report, 'Member warned.');
                self::done('Member warned.');
            });
    }

    public static function suspend(): Action
    {
        return self::make('suspend', 'Suspend', ['users.suspend'], 'warning', Heroicon::OutlinedPauseCircle)
            ->visible(fn (Model $record): bool => self::allowed($record, ['users.suspend'])
                && ! in_array(static::member($record)?->status, [UserStatus::Banned, UserStatus::Deleted, null], true))
            ->modalDescription('The member cannot use the bot until the suspension ends and is told why.')
            ->schema([
                Select::make('days')->label('Duration')->options(self::SUSPEND_DAYS)->default(7)->required()->native(false)
                    ->in(array_keys(self::SUSPEND_DAYS)),
                static::reason(),
            ])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require(...self::permissions($record, ['users.suspend']));
                $days = (int) $data['days'];
                abort_unless(isset(self::SUSPEND_DAYS[$days]), 422);
                $report = self::report($record);
                $action = app(ModerationService::class)->suspend(static::member($record), $admin, now()->addDays($days), $data['reason'], $report);
                if ($action === null) {
                    self::refused('This account cannot be suspended in its current state.');

                    return;
                }
                self::resolve($report, 'Member suspended.');
                self::done('Member suspended.');
            });
    }

    public static function ban(): Action
    {
        return self::make('ban', 'Ban', ['users.ban'], 'danger', Heroicon::OutlinedNoSymbol)
            ->visible(fn (Model $record): bool => self::allowed($record, ['users.ban'])
                && static::member($record)?->status !== UserStatus::Banned
                && (static::member($record)?->status !== UserStatus::Deleted || (static::member($record)?->identity_hash !== null
                    && ! BannedIdentity::query()->where('identity_hash', static::member($record)->identity_hash)->exists())))
            ->modalDescription('Permanent. The ban follows the Telegram identity, also for an account that was already deleted. Premium renewal at Telegram is turned off (paid time is not refunded automatically).')
            ->schema([static::reason()])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require(...self::permissions($record, ['users.ban']));
                $report = self::report($record);
                $action = app(ModerationService::class)->ban(static::member($record), $admin, $data['reason'], $report);
                if ($action === null) {
                    self::refused('This account cannot be banned in its current state.');

                    return;
                }
                self::resolve($report, 'Member banned.');
                self::done('Member banned.');
            });
    }

    /**
     * Super administrators only (members.delete). The same deletion as the member's own /delete: profile,
     * photos, likes, matches and contact data are erased; the anonymous row and identity hash stay for the
     * retention window, so bans, suspensions and the daily like counter still follow the person, and
     * Premium renewal is turned off at Telegram. Optionally the member is told first.
     */
    public static function deleteMember(): Action
    {
        return self::make('deleteMember', 'Delete member', ['members.delete'], 'danger', Heroicon::OutlinedTrash)
            ->visible(fn (Model $record): bool => Access::can('members.delete') && $record instanceof User && $record->status !== UserStatus::Deleted)
            ->authorize(fn (Model $record): bool => Access::can('members.delete') && $record instanceof User && $record->status !== UserStatus::Deleted)
            ->modalDescription('Permanent and cannot be undone. Erases the profile, photos, likes, matches and Telegram contact, exactly like the member\'s own /delete. '
                .'Paid Premium time is not refunded automatically (refund it under Monetization → Payments if needed); renewal is turned off. '
                .'To keep the person out, ban instead (a ban also works after deletion).')
            ->modalSubmitActionLabel('Delete permanently')
            ->schema([
                static::reason(),
                Toggle::make('notify')->label('Tell the member in the bot that their account was removed')->default(true),
                TextInput::make('confirm')->label('Type DELETE to confirm')->required()->in(['DELETE'])
                    ->validationMessages(['in' => 'Type DELETE in capital letters.']),
            ])
            ->action(function (Model $record, array $data, Action $action): void {
                $admin = Access::require('members.delete');
                abort_unless(($data['confirm'] ?? null) === 'DELETE', 422);
                $reason = mb_substr(trim((string) ($data['reason'] ?? '')), 0, 500);
                abort_if($reason === '', 422);
                $member = User::query()->findOrFail($record->getKey());
                if ($member->status === UserStatus::Deleted) {
                    $action->failure();
                    self::refused('This account is already deleted.');

                    return;
                }
                $telegramId = $member->telegram_id;
                $locale = $member->locale ?? config('lovmi.fallback_locale');

                // Under the member's bot lock, like their own /delete: an update being handled right now
                // cannot recreate profile or state rows on the anonymised account afterwards.
                $delete = fn (): bool => app(AccountDeletionService::class)->delete($member);
                try {
                    $deleted = $telegramId !== null
                        ? Cache::lock('lovmi:tg:'.$telegramId, 90)->block(15, $delete)
                        : $delete();
                } catch (LockTimeoutException) {
                    $action->failure();
                    self::refused('The member is using the bot right now. Nothing was deleted; try again in a minute.');

                    return;
                }
                if (! $deleted) {
                    $action->failure();
                    self::refused('This account could not be deleted in its current state.');

                    return;
                }
                app(AuditLogger::class)->log('member.delete', $member, ['reason' => $reason, 'notified' => (bool) ($data['notify'] ?? false)], $admin->id);

                if (($data['notify'] ?? false) && $telegramId !== null) {
                    try {
                        app(TelegramClient::class)->sendMessage($telegramId, __('bot.moderation.account_removed', ['reason' => Html::e($reason)], $locale));
                    } catch (TelegramApiException) {
                        // The member blocked the bot or is unreachable: the deletion stands.
                    }
                }
                self::done('Member deleted.');
            })
            ->successRedirectUrl(fn (): string => MemberResource::getUrl('index'));
    }

    public static function restore(): Action
    {
        return self::make('restore', 'Restore', ['users.restore'], 'success', Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (Model $record): bool => Access::can('users.restore') && (bool) static::member($record)?->isRestricted())
            ->modalDescription('Lifts the suspension or ban and tells the member. After a ban, Premium renewal stays off until the member turns it back on in /premium.')
            ->schema([static::reason()])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require('users.restore');
                $action = app(ModerationService::class)->restore(static::member($record), $admin, $data['reason']);
                $action === null ? self::refused('This account is not restricted.') : self::done('Member restored.');
            });
    }

    public static function liftUnderageLock(): Action
    {
        return self::make('liftUnderageLock', 'Lift under-18 lock', ['users.restore'], 'warning', Heroicon::OutlinedLockOpen)
            ->visible(fn (Model $record): bool => Access::can('users.restore') && static::member($record)?->underage_locked_at !== null
                && static::member($record)?->status !== UserStatus::Deleted)
            ->modalDescription('Only after the person has credibly shown they are 18 or older. Record how in the reason.')
            ->schema([static::reason()])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require('users.restore');
                $action = app(ModerationService::class)->liftUnderageLock(static::member($record), $admin, $data['reason']);
                $action === null ? self::refused('This account is not under-18 locked.') : self::done('Under-18 lock lifted.');
            });
    }

    public static function approveProfile(): Action
    {
        return self::make('approveProfile', 'Approve profile', ['profiles.review'], 'success', Heroicon::OutlinedCheckCircle)
            ->visible(fn (Model $record): bool => Access::can('profiles.review') && self::reviewable($record, ModerationStatus::Approved))
            ->modalDescription('The profile becomes visible in discovery.')
            ->action(function (Model $record): void {
                $admin = Access::require('profiles.review');
                $profile = static::profile($record);
                abort_if($profile === null, 404);
                try {
                    app(ModerationService::class)->approveProfile($profile, $admin);
                } catch (ModerationNotAllowed $e) {
                    self::refused($e->getMessage());

                    return;
                }
                self::done('Profile approved.');
            });
    }

    public static function rejectProfile(): Action
    {
        return self::make('rejectProfile', 'Reject profile', ['profiles.review'], 'danger', Heroicon::OutlinedXCircle)
            ->visible(fn (Model $record): bool => Access::can('profiles.review') && self::reviewable($record, ModerationStatus::Rejected))
            ->modalDescription('The profile is hidden from discovery and the member is told why.')
            ->schema([static::reason()])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require('profiles.review');
                $profile = static::profile($record);
                abort_if($profile === null, 404);
                app(ModerationService::class)->rejectProfile($profile, $admin, $data['reason']);
                self::done('Profile rejected.');
            });
    }

    public static function removePhoto(): Action
    {
        return self::make('removePhoto', 'Remove photo', ['profiles.review'], 'danger', Heroicon::OutlinedPhoto)
            ->visible(fn (Model $record): bool => Access::can('profiles.review') && (static::profile($record)?->photos->count() ?? 0) > 0)
            ->modalDescription('The photo is deleted and the member is told why. Photos are optional: if it is the only one, the profile is shown with the default avatar.')
            ->schema(fn (Model $record): array => [
                Select::make('photo_id')->label('Photo')->required()->native(false)
                    ->options(self::photoOptions($record)),
                static::reason(),
            ])
            ->action(function (Model $record, array $data): void {
                $admin = Access::require('profiles.review');
                // Scoped to this member's profile: an id from another profile is never accepted.
                $photo = static::profile($record)?->photos()->whereKey((int) $data['photo_id'])->first();
                abort_if(! $photo instanceof ProfilePhoto, 404);
                try {
                    app(ModerationService::class)->removePhoto($photo, $admin, $data['reason']);
                } catch (ModerationNotAllowed $e) {
                    self::refused($e->getMessage());

                    return;
                }
                // The page shows the photos from the record loaded for this request: drop them so the
                // list is read again and the removed photo disappears at once.
                static::profile($record)?->unsetRelation('photos');
                if ($record instanceof User) {
                    $record->unsetRelation('profile');
                }
                self::done('Photo removed.');
            });
    }

    public static function reason(string $label = 'Reason'): Textarea
    {
        return Textarea::make('reason')->label($label)->required()->maxLength(1000)->rows(4);
    }

    public static function member(Model $record): ?User
    {
        return match (true) {
            $record instanceof User => $record,
            $record instanceof Report => $record->reportedUser,
            $record instanceof Profile => $record->user,
            default => null,
        };
    }

    public static function profile(Model $record): ?Profile
    {
        return $record instanceof Profile ? $record : static::member($record)?->profile;
    }

    private static function report(Model $record): ?Report
    {
        return $record instanceof Report ? $record : null;
    }

    /**
     * Acting from a report also resolves it, so it needs reports.manage as well.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private static function permissions(Model $record, array $permissions): array
    {
        return $record instanceof Report ? [...$permissions, 'reports.manage'] : $permissions;
    }

    /** @param  list<string>  $permissions */
    private static function allowed(Model $record, array $permissions): bool
    {
        // A general safety report has no reported member, so there is nobody to act on.
        if (static::member($record) === null) {
            return false;
        }

        if ($record instanceof Report && ! in_array($record->status, [ReportStatus::Pending, ReportStatus::InReview], true)) {
            return false;
        }

        foreach (self::permissions($record, $permissions) as $permission) {
            if (! Access::can($permission)) {
                return false;
            }
        }

        return true;
    }

    private static function reviewable(Model $record, ModerationStatus $target): bool
    {
        $profile = static::profile($record);

        // Photos are optional (2026-12-02): a profile without one can be approved like any other.
        return $profile !== null && $profile->is_complete && $profile->moderation_status !== $target;
    }

    /** @return array<int, string> */
    private static function photoOptions(Model $record): array
    {
        return static::profile($record)?->photos()->get()
            ->mapWithKeys(fn (ProfilePhoto $photo): array => [$photo->id => 'Photo '.($photo->position + 1)])->all() ?? [];
    }

    private static function resolve(?Report $report, string $note): void
    {
        if ($report !== null) {
            app(ModerationService::class)->closeReport($report, Access::require('reports.manage'), ReportStatus::Resolved, $note);
        }
    }

    /** @param  list<string>  $permissions */
    private static function make(string $name, string $label, array $permissions, string $color, Heroicon $icon): Action
    {
        return Action::make($name)
            ->label($label)
            ->color($color)
            ->icon($icon)
            ->requiresConfirmation()
            ->modalHeading($label)
            ->visible(fn (Model $record): bool => self::allowed($record, $permissions))
            ->authorize(fn (Model $record): bool => self::allowed($record, $permissions));
    }

    private static function done(string $message): void
    {
        Notification::make()->title($message)->success()->send();
    }

    private static function refused(string $message): void
    {
        Notification::make()->title($message)->warning()->send();
    }
}
