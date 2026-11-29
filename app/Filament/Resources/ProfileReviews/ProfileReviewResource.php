<?php

namespace App\Filament\Resources\ProfileReviews;

use App\Enums\ModerationStatus;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\ProfileReviews\Pages\ListProfileReviews;
use App\Filament\Support\Access;
use App\Filament\Support\Labels;
use App\Filament\Support\ModerationActions;
use App\Models\Profile;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The review queue: complete profiles waiting for a moderator. Held (auto-hidden after reports) first, then oldest. */
class ProfileReviewResource extends Resource
{
    protected static ?string $model = Profile::class;

    protected static ?string $slug = 'profile-review';

    protected static ?string $modelLabel = 'profile';

    protected static ?string $pluralModelLabel = 'profiles to review';

    protected static ?string $navigationLabel = 'Profile review';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|\UnitEnum|null $navigationGroup = 'Moderation';

    protected static ?int $navigationSort = 3;

    protected static bool $isGloballySearchable = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('is_complete', true)
            ->whereIn('moderation_status', [ModerationStatus::Pending->value, ModerationStatus::Held->value, ModerationStatus::Resubmitted->value]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['photos', 'city', 'user:id,public_id,status']))
            ->defaultSort(fn (Builder $query): Builder => $query
                // Hidden profiles first (held after reports, then resubmitted after a rejection), oldest request first.
                ->orderByRaw("CASE moderation_status WHEN 'held' THEN 0 WHEN 'resubmitted' THEN 1 ELSE 2 END")
                ->orderByRaw('review_requested_at NULLS LAST')->orderBy('id'))
            ->columns([
                ViewColumn::make('photos')->label('Photos')->view('filament.photos', ['size' => 96])
                    ->state(fn (Profile $record) => $record->photos),
                TextColumn::make('display_name')->label('Name')
                    ->description(fn (Profile $record): string => trim(($record->age() ?? '?').' · '.($record->cityLabel('en') ?? '—')))
                    ->url(fn (Profile $record): ?string => Access::can('users.view') ? MemberResource::getUrl('view', ['record' => $record->user_id]) : null),
                TextColumn::make('bio')->wrap()->placeholder('—'),
                TextColumn::make('moderation_status')->label('Status')->badge()
                    ->formatStateUsing(fn (ModerationStatus $state): string => Labels::of($state))
                    ->color(fn (ModerationStatus $state): string => Labels::color($state)),
                TextColumn::make('review_requested_at')->label('Waiting since')->since()->placeholder('—'),
            ])
            ->recordUrl(null)
            ->recordActions([
                ModerationActions::approveProfile(),
                ModerationActions::rejectProfile(),
                ModerationActions::removePhoto(),
            ])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProfileReviews::route('/'),
        ];
    }
}
