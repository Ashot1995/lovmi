<?php

namespace App\Filament\Resources\Monetization\FinancialAuditLogs;

use App\Filament\Resources\Monetization\FinancialAuditLogs\Pages\ListFinancialAuditLogs;
use App\Models\AdminUser;
use App\Models\FinancialAuditLog;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only financial audit trail (monetization.view). Ids and values only; nothing changes or removes a row. */
class FinancialAuditLogResource extends Resource
{
    protected static ?string $model = FinancialAuditLog::class;

    protected static ?string $slug = 'financial-audit-log';

    protected static ?string $navigationLabel = 'Financial audit log';

    protected static ?string $pluralModelLabel = 'financial audit log';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentMagnifyingGlass;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?int $navigationSort = 8;

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->select('financial_audit_logs.*')
                ->addSelect(['admin_name' => AdminUser::query()->select('name')->whereColumn('admin_users.id', 'financial_audit_logs.admin_user_id')->limit(1)]))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('Y-m-d H:i:s'),
                TextColumn::make('admin_name')->label('Administrator')->placeholder('System'),
                TextColumn::make('action')->fontFamily('mono'),
                TextColumn::make('subject')->placeholder('—')
                    ->state(fn (FinancialAuditLog $record): ?string => $record->subject_type ? $record->subject_type.' #'.$record->subject_id : null),
                TextColumn::make('metadata')->placeholder('—')->wrap()
                    ->state(fn (FinancialAuditLog $record): ?string => empty($record->metadata) ? null : json_encode($record->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            ])
            ->filters([
                SelectFilter::make('action')
                    ->options(fn (): array => FinancialAuditLog::query()->distinct()->orderBy('action')->pluck('action', 'action')->all()),
            ])
            ->recordUrl(null)
            ->recordActions([])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFinancialAuditLogs::route('/'),
        ];
    }
}
