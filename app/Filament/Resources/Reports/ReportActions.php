<?php

namespace App\Filament\Resources\Reports;

use App\Enums\ReportStatus;
use App\Filament\Support\Access;
use App\Filament\Support\ModerationActions;
use App\Models\Report;
use App\Services\ModerationService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/** Report actions shared by the list rows and the view page. All require reports.manage, checked again in the handler. */
class ReportActions
{
    /** @return list<Action|ActionGroup> */
    public static function all(): array
    {
        return [
            static::assign(),
            static::close('resolve', 'Resolve', ReportStatus::Resolved, 'success', Heroicon::OutlinedCheckCircle),
            static::close('dismiss', 'Dismiss', ReportStatus::Dismissed, 'gray', Heroicon::OutlinedXCircle),
            ActionGroup::make([
                ModerationActions::warn(),
                ModerationActions::suspend(),
                ModerationActions::ban(),
            ])->label('Act on member')->icon(Heroicon::OutlinedScale)->button()->color('warning'),
        ];
    }

    public static function isOpen(Report $record): bool
    {
        return in_array($record->status, [ReportStatus::Pending, ReportStatus::InReview], true);
    }

    private static function assign(): Action
    {
        $allowed = fn (Report $record): bool => Access::can('reports.manage') && static::isOpen($record)
            && $record->assigned_admin_id !== Access::admin()?->id;

        return Action::make('assign')
            ->label('Assign to me')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('info')
            ->visible($allowed)
            ->authorize($allowed)
            ->action(function (Report $record): void {
                $admin = Access::require('reports.manage');
                abort_unless(static::isOpen($record), 409);
                app(ModerationService::class)->assignReport($record, $admin);
                Notification::make()->title('Report assigned to you.')->success()->send();
            });
    }

    private static function close(string $name, string $label, ReportStatus $status, string $color, Heroicon $icon): Action
    {
        $allowed = fn (Report $record): bool => Access::can('reports.manage') && static::isOpen($record);

        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading($label.' report')
            ->schema([Textarea::make('note')->label('Resolution note')->maxLength(2000)->rows(3)])
            ->action(function (Report $record, array $data) use ($status, $label): void {
                $admin = Access::require('reports.manage');
                abort_unless(static::isOpen($record), 409);
                app(ModerationService::class)->closeReport($record, $admin, $status, filled($data['note'] ?? null) ? $data['note'] : null);
                Notification::make()->title('Report '.strtolower($label).'d.')->success()->send();
            });
    }
}
