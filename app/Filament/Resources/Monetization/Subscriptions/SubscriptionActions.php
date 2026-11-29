<?php

namespace App\Filament\Resources\Monetization\Subscriptions;

use App\Enums\UserStatus;
use App\Filament\Support\Access;
use App\Filament\Support\MonetizationAudit;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\SubscriptionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Complimentary Premium management (subscriptions.manage, re-checked in every handler). SubscriptionService writes the financial trail. */
class SubscriptionActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [static::extend(), static::revoke()];
    }

    public static function days(): TextInput
    {
        return TextInput::make('days')->label('Days')->required()->integer()->minValue(1)->maxValue(365)->default(30);
    }

    private static function validDays(mixed $days): int
    {
        $days = filter_var($days, FILTER_VALIDATE_INT);
        abort_if($days === false || $days < 1 || $days > 365, 422);

        return $days;
    }

    public static function extend(): Action
    {
        // Only complimentary Premium: free days on a Stars subscription would be absorbed by the next
        // paid renewal (Telegram still charges on its own schedule), so the member would pay for them.
        // Same member rule as a grant (an active or hidden account with this identity), so the button is
        // never offered where the server would refuse it.
        $allowed = fn (Subscription $record): bool => Access::can('subscriptions.manage') && $record->source === 'complimentary'
            && in_array($record->status, ['active', 'cancelled', 'expired'], true)
            && ($member = $record->user) !== null
            && $member->identity_hash === $record->identity_hash
            && in_array($member->status, [UserStatus::Active, UserStatus::Hidden], true);

        return Action::make('extend')
            ->label('Extend')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('info')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading('Extend Premium')
            ->modalDescription('Adds free days to the end of this complimentary Premium (or from now if it already ended). For paid Premium, grant complimentary Premium on the member instead.')
            ->schema([static::days()])
            ->action(function (Subscription $record, array $data): void {
                $admin = Access::require('subscriptions.manage');
                $record = Subscription::query()->findOrFail($record->id);
                abort_unless($record->source === 'complimentary' && in_array($record->status, ['active', 'cancelled', 'expired'], true), 409);
                $days = static::validDays($data['days'] ?? null);
                try {
                    app(SubscriptionService::class)->extend($record, $days, $admin);
                } catch (HttpException) {
                    Notification::make()->title('This Premium cannot be extended any more (the member is no longer active).')->warning()->send();

                    return;
                }
                $record->refresh();
                MonetizationAudit::general('subscription.extend', $record, ['days' => $days, 'until' => $record->current_period_end->toIso8601String()], $admin->id);
                Notification::make()->title('Premium extended until '.$record->current_period_end->format('Y-m-d H:i').' UTC.')->success()->send();
            });
    }

    public static function revoke(): Action
    {
        $allowed = fn (Subscription $record): bool => Access::can('subscriptions.manage') && $record->source === 'complimentary' && $record->status !== 'revoked';

        return Action::make('revoke')
            ->label('Revoke')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading('Revoke complimentary Premium')
            ->modalDescription('Premium from this grant ends now. Only complimentary Premium can be revoked; paid Premium ends through a refund.')
            ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(3)])
            ->action(function (Subscription $record, array $data): void {
                $admin = Access::require('subscriptions.manage');
                $record = Subscription::query()->findOrFail($record->id);
                if (! app(SubscriptionService::class)->revoke($record, $admin, (string) $data['reason'])) {
                    Notification::make()->title('Only active complimentary Premium can be revoked.')->warning()->send();

                    return;
                }
                MonetizationAudit::general('subscription.revoke', $record, ['reason' => mb_substr((string) $data['reason'], 0, 200)], $admin->id);
                Notification::make()->title('Complimentary Premium revoked.')->success()->send();
            });
    }

    /** Header action on the member view page. */
    public static function grant(): Action
    {
        $allowed = fn (User $record): bool => Access::can('subscriptions.manage') && $record->identity_hash !== null
            && in_array($record->status, [UserStatus::Active, UserStatus::Hidden], true);

        return Action::make('grantPremium')
            ->label('Grant complimentary Premium')
            ->icon(Heroicon::OutlinedGift)
            ->color('success')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading('Grant complimentary Premium')
            ->modalDescription('The member gets Premium for the chosen number of days, free of charge, and is notified in the bot. It does not renew.')
            ->schema([
                static::days(),
                Textarea::make('note')->label('Internal note')->maxLength(500)->rows(3),
            ])
            ->action(function (User $record, array $data): void {
                $admin = Access::require('subscriptions.manage');
                abort_unless($record->identity_hash !== null && in_array($record->status, [UserStatus::Active, UserStatus::Hidden], true), 409);
                $days = static::validDays($data['days'] ?? null);
                $note = filled($data['note'] ?? null) ? (string) $data['note'] : null;
                $subscription = app(SubscriptionService::class)->grantComplimentary($record, $days, $admin, $note);
                MonetizationAudit::general('subscription.grant', $subscription, ['user_id' => $record->id, 'days' => $days], $admin->id);
                Notification::make()->title('Complimentary Premium granted until '.$subscription->current_period_end->format('Y-m-d H:i').' UTC.')->success()->send();
            });
    }
}
