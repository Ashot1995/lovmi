<?php

namespace App\Filament\Resources\AuditLogs;

use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AdminUser;
use App\Models\AuditLog;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only audit trail. There is no page, action or policy ability that changes or removes a row. */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static ?string $slug = 'audit-log';

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $pluralModelLabel = 'audit log';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'Records';

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('admin:id,name'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('Y-m-d H:i:s'),
                TextColumn::make('admin.name')->label('Administrator')->placeholder('System'),
                TextColumn::make('action')->fontFamily('mono'),
                TextColumn::make('subject')->placeholder('—')
                    ->state(fn (AuditLog $record): ?string => $record->subject_type ? $record->subject_type.' #'.$record->subject_id : null),
                TextColumn::make('metadata')->placeholder('—')->wrap()
                    ->state(fn (AuditLog $record): ?string => empty($record->metadata) ? null : json_encode($record->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                TextColumn::make('ip_address')->label('IP')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->options(fn (): array => AuditLog::query()->distinct()->orderBy('action')->pluck('action', 'action')->all()),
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
            'index' => ListAuditLogs::route('/'),
        ];
    }
}
