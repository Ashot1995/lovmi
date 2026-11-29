<?php

namespace App\Filament\Resources\Monetization\Subscriptions;

use App\Filament\Resources\Monetization\Payments\PaymentResource;
use App\Filament\Resources\Monetization\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Monetization\Subscriptions\Pages\ViewSubscription;
use App\Filament\Support\Access;
use App\Filament\Support\MemberRef;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\Subscription;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Premium subscriptions. Viewed with subscriptions.manage or payments.view; changed only through SubscriptionActions. */
class SubscriptionResource extends Resource
{
    protected static ?string $model = Subscription::class;

    protected static ?string $slug = 'subscriptions';

    protected static ?string $navigationLabel = 'Subscriptions';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?int $navigationSort = 4;

    protected static bool $isGloballySearchable = false;

    public const STATUSES = ['active' => 'Active', 'cancelled' => 'Renewal cancelled', 'expired' => 'Expired', 'refunded' => 'Refunded', 'revoked' => 'Revoked'];

    public const SOURCES = ['stars' => 'Telegram Stars', 'complimentary' => 'Complimentary'];

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'active' => 'success',
            'cancelled' => 'warning',
            'refunded', 'revoked' => 'danger',
            default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user.profile'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('started_at')->orderByDesc('id'))
            ->searchPlaceholder('Member public ID or name')
            ->columns([
                TextColumn::make('member')->label('Member')->placeholder('Deleted account')
                    ->state(fn (Subscription $record): ?string => MemberRef::label($record->user))
                    ->url(fn (Subscription $record): ?string => MemberRef::url($record->user_id))
                    ->searchable(query: fn (Builder $query, string $search): Builder => MemberRef::search($query, $search)),
                TextColumn::make('source')->badge()->formatStateUsing(fn (string $state): string => self::SOURCES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'stars' ? 'info' : 'gray'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => static::statusColor($state)),
                IconColumn::make('auto_renew')->label('Auto-renew')->boolean(),
                TextColumn::make('started_at')->label('Started')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('current_period_end')->label('Period end')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('telegram_payment_charge_id')->label('Charge ID')->fontFamily('mono')->placeholder('—')->limit(24)->copyable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::STATUSES),
                SelectFilter::make('source')->options(self::SOURCES),
            ])
            ->recordActions(SubscriptionActions::all())
            ->toolbarActions([]);
    }

    /** Payments of this subscription: the charge that opened it and every renewal of the same order. */
    public static function payments(Subscription $subscription): Collection
    {
        if ($subscription->telegram_payment_charge_id === null) {
            return collect();
        }
        $orderId = Payment::query()->where('telegram_payment_charge_id', $subscription->telegram_payment_charge_id)->value('order_id');

        return Payment::query()
            ->where(fn (Builder $query) => $query->where('telegram_payment_charge_id', $subscription->telegram_payment_charge_id)
                ->when($orderId, fn (Builder $q) => $q->orWhere('order_id', $orderId)))
            ->orderByDesc('paid_at')->orderByDesc('id')->limit(100)->get();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Subscription')->columns(4)->schema([
                TextEntry::make('member')->label('Member')->placeholder('Deleted account')
                    ->state(fn (Subscription $record): ?string => MemberRef::label($record->user))
                    ->url(fn (Subscription $record): ?string => MemberRef::url($record->user_id)),
                TextEntry::make('source')->badge()->formatStateUsing(fn (string $state): string => self::SOURCES[$state] ?? $state),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => static::statusColor($state)),
                IconEntry::make('auto_renew')->label('Auto-renew')->boolean(),
                TextEntry::make('started_at')->label('Started')->dateTime('Y-m-d H:i T'),
                TextEntry::make('current_period_end')->label('Period end')->dateTime('Y-m-d H:i T'),
                TextEntry::make('cancelled_at')->label('Renewal cancelled at')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('ended_at')->label('Ended at')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('telegram_payment_charge_id')->label('Charge ID')->fontFamily('mono')->placeholder('—')->copyable()->columnSpan(2),
                TextEntry::make('granted_by')->label('Granted by')->placeholder('—')
                    ->state(fn (Subscription $record): ?string => $record->granted_by_id ? AdminUser::query()->whereKey($record->granted_by_id)->value('name') : null),
                TextEntry::make('note')->placeholder('—'),
            ]),
            Section::make('Payments')
                ->description('The charge that started this subscription and the renewals of the same order.')
                ->visible(fn (): bool => Access::can('payments.view'))
                ->schema([
                    RepeatableEntry::make('payments')->hiddenLabel()->placeholder('No payments (complimentary or not linked)')
                        ->state(fn (Subscription $record) => static::payments($record))
                        ->table([TableColumn::make('Payment'), TableColumn::make('Paid at'), TableColumn::make('Stars'), TableColumn::make('Status'), TableColumn::make('Renewal')])
                        ->schema([
                            TextEntry::make('public_id')->fontFamily('mono')
                                ->url(fn (Payment $record): string => PaymentResource::getUrl('view', ['record' => $record])),
                            TextEntry::make('paid_at')->dateTime('Y-m-d H:i'),
                            TextEntry::make('stars'),
                            TextEntry::make('status')->badge(),
                            TextEntry::make('is_recurring')->formatStateUsing(fn (Payment $record): string => $record->is_recurring && ! $record->is_first_recurring ? 'Renewal' : 'First'),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptions::route('/'),
            'view' => ViewSubscription::route('/{record}'),
        ];
    }
}
