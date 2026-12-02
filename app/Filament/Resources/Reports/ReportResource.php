<?php

namespace App\Filament\Resources\Reports;

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Reports\Pages\ListReports;
use App\Filament\Resources\Reports\Pages\ViewReport;
use App\Filament\Support\Access;
use App\Filament\Support\Labels;
use App\Models\Report;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Reports are never created, edited or deleted from the panel (ReportPolicy); they are assigned and closed through actions. */
class ReportResource extends Resource
{
    protected static ?string $model = Report::class;

    protected static ?string $slug = 'reports';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|\UnitEnum|null $navigationGroup = 'Moderation';

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationBadge(): ?string
    {
        if (! Access::can('reports.view')) {
            return null;
        }

        $open = (int) cache()->remember('lovmi:admin:open-reports', 30, fn (): int => Report::query()->where('status', ReportStatus::Pending)->count());

        return $open > 0 ? (string) $open : null;
    }

    public static function memberUrl(?int $userId): ?string
    {
        return $userId !== null && Access::can('users.view') ? MemberResource::getUrl('view', ['record' => $userId]) : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['reportedUser.profile', 'reporter:id,public_id', 'assignedAdmin:id,name']))
            // Most urgent first, then oldest first within the same priority.
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('priority')->orderBy('created_at')->orderBy('id'))
            ->columns([
                TextColumn::make('priority')->badge()->color(fn (int $state): string => Labels::priorityColor($state)),
                TextColumn::make('category')->formatStateUsing(fn (ReportCategory $state): string => Labels::of($state)),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (ReportStatus $state): string => Labels::of($state))
                    ->color(fn (ReportStatus $state): string => Labels::color($state)),
                TextColumn::make('reported_member')->label('Reported member')->placeholder('General report')
                    ->state(fn (Report $record): ?string => $record->reportedUser === null ? null
                        : ($record->reportedUser->profile?->display_name ?? $record->reportedUser->public_id))
                    ->url(fn (Report $record): ?string => static::memberUrl($record->reported_user_id)),
                TextColumn::make('reporter.public_id')->label('Reporter')->fontFamily('mono')->placeholder('—'),
                TextColumn::make('context'),
                TextColumn::make('assignedAdmin.name')->label('Assigned to')->placeholder('Unassigned'),
                TextColumn::make('created_at')->label('Created')->dateTime('Y-m-d H:i'),
            ])
            ->filters([
                SelectFilter::make('category')->options(Labels::options(ReportCategory::class)),
            ])
            ->recordActions(ReportActions::all())
            ->toolbarActions([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Report')->columns(4)->schema([
                TextEntry::make('public_id')->label('Report ID')->fontFamily('mono'),
                TextEntry::make('priority')->badge()->color(fn (int $state): string => Labels::priorityColor($state)),
                TextEntry::make('category')->formatStateUsing(fn (ReportCategory $state): string => Labels::of($state)),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (ReportStatus $state): string => Labels::of($state))
                    ->color(fn (ReportStatus $state): string => Labels::color($state)),
                TextEntry::make('context'),
                TextEntry::make('reporter.public_id')->label('Reporter')->fontFamily('mono')->placeholder('—'),
                TextEntry::make('assignedAdmin.name')->label('Assigned to')->placeholder('Unassigned'),
                TextEntry::make('created_at')->label('Created')->dateTime('Y-m-d H:i'),
                TextEntry::make('description')->placeholder('No description')->columnSpanFull(),
                TextEntry::make('like_message')->label('💌 Personal message they sent the reporter')->columnSpanFull()
                    ->visible(fn ($record): bool => filled($record?->like_message)),
                TextEntry::make('resolvedBy.name')->label('Closed by')->placeholder('—'),
                TextEntry::make('resolved_at')->label('Closed at')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('resolution_note')->label('Resolution note')->placeholder('—')->columnSpan(2),
            ]),
            Section::make('Reported member')
                ->visible(fn (Report $record): bool => $record->reported_user_id !== null)
                ->columns(4)
                ->schema([
                    TextEntry::make('reportedUser.profile.display_name')->label('Name')->placeholder('—')
                        ->url(fn (Report $record): ?string => static::memberUrl($record->reported_user_id)),
                    TextEntry::make('reportedUser.public_id')->label('Public ID')->fontFamily('mono'),
                    TextEntry::make('reportedUser.status')->label('Account status')->badge()
                        ->formatStateUsing(fn ($state): ?string => Labels::of($state))
                        ->color(fn ($state): string => Labels::color($state)),
                    TextEntry::make('reportedUser.warnings_count')->label('Warnings'),
                    TextEntry::make('age')->state(fn (Report $record): ?int => $record->reportedUser?->profile?->age())->placeholder('—'),
                    TextEntry::make('city')->state(fn (Report $record): ?string => $record->reportedUser?->profile?->cityLabel('en'))->placeholder('—'),
                    TextEntry::make('reportedUser.profile.moderation_status')->label('Profile moderation')->badge()->placeholder('—')
                        ->formatStateUsing(fn ($state): ?string => Labels::of($state))
                        ->color(fn ($state): string => Labels::color($state)),
                    TextEntry::make('reportedUser.profile.bio')->label('Bio')->placeholder('—')->columnSpanFull(),
                    ViewEntry::make('photos')->label('Photos')->view('filament.photos')->columnSpanFull()
                        ->visible(fn (): bool => Access::canAny('users.view', 'profiles.review'))
                        ->state(fn (Report $record) => $record->reportedUser?->profile?->photos ?? collect()),
                ]),
            Section::make('Other reports about this member')
                ->visible(fn (Report $record): bool => $record->reported_user_id !== null)
                ->schema([
                    RepeatableEntry::make('other_reports')->hiddenLabel()->placeholder('No other reports')
                        ->state(fn (Report $record) => Report::query()->with('reporter:id,public_id')
                            ->where('reported_user_id', $record->reported_user_id)->whereKeyNot($record->id)
                            ->latest()->limit(50)->get())
                        ->table([TableColumn::make('Created'), TableColumn::make('Category'), TableColumn::make('Status'), TableColumn::make('Reporter'), TableColumn::make('Description')])
                        ->schema([
                            TextEntry::make('created_at')->dateTime('Y-m-d H:i'),
                            TextEntry::make('category')->formatStateUsing(fn ($state): ?string => Labels::of($state)),
                            TextEntry::make('status')->badge()->formatStateUsing(fn ($state): ?string => Labels::of($state))->color(fn ($state): string => Labels::color($state)),
                            TextEntry::make('reporter.public_id')->placeholder('—')->fontFamily('mono'),
                            TextEntry::make('description')->placeholder('—')->limit(200)
                                ->url(fn (Report $record): string => static::getUrl('view', ['record' => $record])),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReports::route('/'),
            'view' => ViewReport::route('/{record}'),
        ];
    }
}
