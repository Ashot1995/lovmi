<?php

namespace App\Filament\Resources\ModerationActions;

use App\Enums\ModerationActionType;
use App\Filament\Resources\ModerationActions\Pages\ListModerationActions;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Support\Labels;
use App\Models\AdminUser;
use App\Models\ModerationAction;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only history. There is no page, action or policy ability that changes or removes a row. */
class ModerationActionResource extends Resource
{
    protected static ?string $model = ModerationAction::class;

    protected static ?string $slug = 'moderation-history';

    protected static ?string $navigationLabel = 'Moderation history';

    protected static ?string $pluralModelLabel = 'moderation history';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Records';

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user:id,public_id', 'admin:id,name']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('Y-m-d H:i'),
                TextColumn::make('action')->badge()
                    ->formatStateUsing(fn (ModerationActionType $state): string => Labels::of($state))
                    ->color(fn (ModerationActionType $state): string => Labels::color($state)),
                TextColumn::make('user.public_id')->label('Member')->fontFamily('mono')
                    ->url(fn (ModerationAction $record): ?string => ReportResource::memberUrl($record->user_id)),
                TextColumn::make('admin.name')->label('Administrator')->placeholder('System'),
                TextColumn::make('reason')->wrap()->limit(200)->placeholder('—'),
                TextColumn::make('expires_at')->label('Expires')->dateTime('Y-m-d H:i')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('action')->label('Action type')->options(Labels::options(ModerationActionType::class)),
                SelectFilter::make('admin_user_id')->label('Administrator')
                    ->options(fn (): array => AdminUser::query()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordUrl(null)
            ->recordActions([])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListModerationActions::route('/'),
        ];
    }
}
