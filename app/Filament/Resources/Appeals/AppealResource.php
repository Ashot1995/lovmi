<?php

namespace App\Filament\Resources\Appeals;

use App\Enums\AppealStatus;
use App\Enums\ModerationActionType;
use App\Filament\Resources\Appeals\Pages\ListAppeals;
use App\Filament\Resources\Appeals\Pages\ViewAppeal;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Support\Access;
use App\Filament\Support\Labels;
use App\Models\Appeal;
use App\Services\ModerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AppealResource extends Resource
{
    protected static ?string $model = Appeal::class;

    protected static ?string $slug = 'appeals';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|\UnitEnum|null $navigationGroup = 'Moderation';

    protected static ?int $navigationSort = 4;

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user.profile', 'reviewedBy:id,name']))
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
                ->orderBy('created_at')->orderBy('id'))
            ->columns([
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (AppealStatus $state): string => Labels::of($state))
                    ->color(fn (AppealStatus $state): string => Labels::color($state)),
                TextColumn::make('member')->state(fn (Appeal $record): string => $record->user->profile?->display_name ?? $record->user->public_id)
                    ->url(fn (Appeal $record): ?string => ReportResource::memberUrl($record->user_id)),
                TextColumn::make('user.status')->label('Account status')->badge()
                    ->formatStateUsing(fn ($state): ?string => Labels::of($state))
                    ->color(fn ($state): string => Labels::color($state)),
                TextColumn::make('message')->limit(120)->wrap(),
                TextColumn::make('reviewedBy.name')->label('Reviewed by')->placeholder('—'),
                TextColumn::make('created_at')->label('Created')->dateTime('Y-m-d H:i'),
            ])
            ->filters([
                SelectFilter::make('status')->options(Labels::options(AppealStatus::class)),
            ])
            ->recordActions(static::decisionActions())
            ->toolbarActions([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Appeal')->columns(4)->schema([
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (AppealStatus $state): string => Labels::of($state))
                    ->color(fn (AppealStatus $state): string => Labels::color($state)),
                TextEntry::make('member')->state(fn (Appeal $record): string => $record->user->profile?->display_name ?? $record->user->public_id)
                    ->url(fn (Appeal $record): ?string => ReportResource::memberUrl($record->user_id)),
                TextEntry::make('user.status')->label('Account status')->badge()
                    ->formatStateUsing(fn ($state): ?string => Labels::of($state))
                    ->color(fn ($state): string => Labels::color($state)),
                TextEntry::make('created_at')->label('Created')->dateTime('Y-m-d H:i'),
                TextEntry::make('message')->columnSpanFull(),
                TextEntry::make('reviewedBy.name')->label('Reviewed by')->placeholder('—'),
                TextEntry::make('reviewed_at')->label('Reviewed at')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('decision_note')->label('Decision note')->placeholder('—')->columnSpan(2),
            ]),
            Section::make('Restriction history')->schema([
                RepeatableEntry::make('history')->hiddenLabel()->placeholder('No moderation actions')
                    ->state(fn (Appeal $record) => $record->user->moderationActions()->with('admin:id,name')
                        ->where('action', '<>', ModerationActionType::Note->value)
                        ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get())
                    ->table([TableColumn::make('When'), TableColumn::make('Action'), TableColumn::make('By'), TableColumn::make('Reason'), TableColumn::make('Expires')])
                    ->schema([
                        TextEntry::make('created_at')->dateTime('Y-m-d H:i'),
                        TextEntry::make('action')->badge()
                            ->formatStateUsing(fn (ModerationActionType $state): string => Labels::of($state))
                            ->color(fn (ModerationActionType $state): string => Labels::color($state)),
                        TextEntry::make('admin.name')->placeholder('System'),
                        TextEntry::make('reason')->placeholder('—'),
                        TextEntry::make('expires_at')->dateTime('Y-m-d H:i')->placeholder('—'),
                    ]),
            ]),
        ]);
    }

    /** @return list<Action> */
    public static function decisionActions(): array
    {
        return [
            static::decide('accept', 'Accept', true, 'success', Heroicon::OutlinedCheckCircle),
            static::decide('reject', 'Reject', false, 'danger', Heroicon::OutlinedXCircle),
        ];
    }

    private static function decide(string $name, string $label, bool $accept, string $color, Heroicon $icon): Action
    {
        $allowed = fn (Appeal $record): bool => Access::can('appeals.manage') && $record->status === AppealStatus::Pending;

        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading($label.' appeal')
            ->modalDescription($accept
                ? 'Lifts the restriction (or re-approves the profile) and tells the member.'
                : 'The restriction stays and the member is told, with your note.')
            ->schema([Textarea::make('note')->label('Note')->maxLength(1000)->rows(3)->required(! $accept)])
            ->action(function (Appeal $record, array $data) use ($accept): void {
                $admin = Access::require('appeals.manage');
                abort_unless($record->status === AppealStatus::Pending, 409);
                app(ModerationService::class)->decideAppeal($record, $admin, $accept, filled($data['note'] ?? null) ? $data['note'] : null);
                Notification::make()->title($accept ? 'Appeal accepted.' : 'Appeal rejected.')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAppeals::route('/'),
            'view' => ViewAppeal::route('/{record}'),
        ];
    }
}
