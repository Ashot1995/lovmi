<?php

namespace App\Filament\Resources\Monetization\AdCampaigns;

use App\Filament\Support\Access;
use App\Filament\Support\MonetizationStats;
use App\Models\AdCampaign;
use App\Models\AdminUser;
use App\Monetization\FinancialAudit;
use App\Services\AuditLogger;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The campaign status workflow: draft → pending → approved ⇄ paused → ended (pending → rejected → pending).
 * Every transition is guarded on the current status in the UPDATE itself, so two administrators acting at
 * once cannot skip a step. Permissions are re-checked in every handler.
 */
class AdCampaignActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [static::submit(), static::approve(), static::reject(), static::pause(), static::resume(), static::end()];
    }

    /** The reviewer must be neither the author nor the last content editor, except a super administrator. */
    public static function mayReview(AdCampaign $record, ?AdminUser $admin = null): bool
    {
        $admin ??= Access::admin();
        if ($admin === null || ! $admin->hasPermission('ads.review')) {
            return false;
        }

        if ($admin->hasRole('super_admin')) {
            return true;
        }

        return $record->created_by_id !== $admin->id && $record->content_edited_by_id !== $admin->id;
    }

    public static function submit(): Action
    {
        return static::transition('submit', 'Submit for review', 'ads.manage', ['draft', 'rejected'], 'pending',
            'info', Heroicon::OutlinedPaperAirplane,
            'The campaign is sent to a reviewer. It is not shown to anyone until it is approved.',
            fn (): array => ['reviewed_by_id' => null, 'reviewed_at' => null]);
    }

    public static function approve(): Action
    {
        return static::transition('approve', 'Approve', 'ads.review', ['pending'], 'approved',
            'success', Heroicon::OutlinedCheckCircle,
            fn (AdCampaign $record): string => 'The campaign goes live inside its date window and targeting. You approve exactly this version (v'
                .$record->content_version.'). Advertiser: '.($record->advertiser ?: '—').' · Link: '.($record->url ?: '—')
                .' · Text: '.mb_strimwidth((string) $record->text, 0, 300, '…').' If it changes before you confirm, the approval is refused.',
            fn (AdminUser $admin): array => ['reviewed_by_id' => $admin->id, 'reviewed_at' => now(), 'review_note' => null],
            extra: fn (AdCampaign $record): bool => static::mayReview($record),
            schema: [Hidden::make('version')],
            fill: fn (AdCampaign $record): array => ['version' => $record->content_version],
            versioned: true);
    }

    public static function reject(): Action
    {
        return static::transition('reject', 'Reject', 'ads.review', ['pending'], 'rejected',
            'danger', Heroicon::OutlinedXCircle,
            'The campaign goes back to its author with your note. It can be edited and submitted again.',
            fn (AdminUser $admin, array $data): array => ['reviewed_by_id' => $admin->id, 'reviewed_at' => now(), 'review_note' => mb_substr(trim((string) $data['note']), 0, 500)],
            extra: fn (AdCampaign $record): bool => static::mayReview($record),
            schema: [Textarea::make('note')->label('Note for the author')->required()->maxLength(500)->rows(3)],
            validate: fn (array $data): bool => trim((string) ($data['note'] ?? '')) !== '');
    }

    public static function pause(): Action
    {
        return static::transition('pause', 'Pause', 'ads.manage', ['approved'], 'paused',
            'warning', Heroicon::OutlinedPauseCircle, 'The campaign stops being shown until it is resumed.');
    }

    public static function resume(): Action
    {
        return static::transition('resume', 'Resume', 'ads.manage', ['paused'], 'approved',
            'success', Heroicon::OutlinedPlayCircle, 'The approved campaign is shown again (inside its date window and limits).');
    }

    public static function end(): Action
    {
        return static::transition('end', 'End campaign', 'ads.manage', ['draft', 'pending', 'approved', 'rejected', 'paused'], 'ended',
            'gray', Heroicon::OutlinedStopCircle, 'Final: the campaign is never shown again and can no longer be edited. Its statistics are kept.');
    }

    /**
     * @param  list<string>  $from
     * @param  (Closure(AdminUser, array): array)|null  $changes
     * @param  (Closure(AdCampaign): bool)|null  $extra
     * @param  (Closure(array): bool)|null  $validate
     */
    private static function transition(
        string $name, string $label, string $permission, array $from, string $to, string $color, Heroicon $icon, string|Closure $description,
        ?Closure $changes = null, ?Closure $extra = null, array $schema = [], ?Closure $validate = null, ?Closure $fill = null, bool $versioned = false,
    ): Action {
        $allowed = fn (AdCampaign $record): bool => Access::can($permission) && in_array($record->status, $from, true)
            && ($extra === null || $extra($record));

        return Action::make($name)
            ->label($label)
            ->color($color)
            ->icon($icon)
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading($label.'?')
            ->modalDescription($description)
            ->schema($schema)
            ->fillForm($fill ?? fn (): array => [])
            ->action(function (AdCampaign $record, array $data) use ($name, $permission, $from, $to, $changes, $extra, $validate, $versioned): void {
                $admin = Access::require($permission);
                $record = AdCampaign::query()->findOrFail($record->id);
                abort_if($extra !== null && ! $extra($record), 403);
                abort_if($validate !== null && ! $validate($data), 422);
                $before = $record->status;

                $updated = AdCampaign::query()->whereKey($record->id)->whereIn('status', $from)
                    ->when($versioned, fn ($query) => $query->where('content_version', (int) ($data['version'] ?? 0)))
                    ->update(['status' => $to, 'updated_at' => now(), ...($changes ? $changes($admin, $data) : [])]);
                if ($updated !== 1) {
                    Notification::make()->title('The campaign changed in the meantime. Reload and try again.')->warning()->send();

                    return;
                }

                // The free-text note stays on the campaign row and in the general audit log; the financial
                // trail (readable by analysts) gets ids and values only.
                $metadata = ['from' => $before, 'to' => $to];
                app(AuditLogger::class)->log('ad.'.$name, $record, $metadata
                    + ($name === 'reject' ? ['note' => mb_substr(trim((string) $data['note']), 0, 200)] : []), $admin->id);
                app(FinancialAudit::class)->log('ad.'.$name, $record, $metadata + ($name === 'reject' ? ['note_given' => true] : []), $admin->id);
                MonetizationStats::forget();
                Notification::make()->title('Campaign: '.(AdCampaignResource::STATUSES[$to] ?? $to).'.')->success()->send();
            });
    }
}
