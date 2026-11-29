<?php

namespace App\Filament\Resources\Monetization\Payments;

use App\Filament\Resources\Monetization\Payments\Pages\ListPayments;
use App\Filament\Resources\Monetization\Payments\Pages\ViewPayment;
use App\Filament\Resources\Monetization\Products\ProductResource;
use App\Filament\Support\MemberRef;
use App\Models\AdminUser;
use App\Models\FinancialAuditLog;
use App\Models\Payment;
use Filament\Forms\Components\DatePicker;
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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recorded Telegram Stars payments (payments.view). Permanent records: no create, edit or delete.
 * The Telegram user id and the identity hash are never shown or exported.
 */
class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static ?string $slug = 'payments';

    protected static ?string $navigationLabel = 'Payments';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?int $navigationSort = 5;

    protected static bool $isGloballySearchable = false;

    public const STATUSES = ['paid' => 'Paid', 'refunded' => 'Refunded'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user:id,public_id', 'product:id,code']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('paid_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('public_id')->label('Payment')->fontFamily('mono')->searchable(),
                TextColumn::make('paid_at')->label('Paid at')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('user.public_id')->label('Member')->fontFamily('mono')->placeholder('Deleted account')
                    ->url(fn (Payment $record): ?string => MemberRef::url($record->user_id)),
                TextColumn::make('product.code')->label('Product')->fontFamily('mono')->placeholder('—'),
                TextColumn::make('kind')->formatStateUsing(fn (string $state): string => ProductResource::KIND_LABELS[$state] ?? $state),
                TextColumn::make('stars')->numeric()->suffix(' ⭐')->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'refunded' ? 'danger' : 'success'),
                TextColumn::make('refunded_stars')->label('Refunded')->numeric(),
                TextColumn::make('telegram_payment_charge_id')->label('Charge ID')->fontFamily('mono')->limit(20)->copyable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('telegram_payment_charge_id', trim($search))),
                IconColumn::make('is_recurring')->label('Recurring')->boolean(),
            ])
            ->filters(static::filters())
            ->recordActions([PaymentActions::refund()])
            ->toolbarActions([]);
    }

    /** @return list<SelectFilter|Filter> */
    public static function filters(): array
    {
        return [
            SelectFilter::make('status')->options(self::STATUSES),
            SelectFilter::make('kind')->options(ProductResource::KIND_LABELS),
            Filter::make('paid_at')
                ->schema([
                    DatePicker::make('paid_from')->label('Paid from (UTC)'),
                    DatePicker::make('paid_until')->label('Paid until (UTC)'),
                ])
                ->query(fn (Builder $query, array $data): Builder => $query
                    ->when($data['paid_from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('paid_at', '>=', $date))
                    ->when($data['paid_until'] ?? null, fn (Builder $q, string $date) => $q->whereDate('paid_at', '<=', $date))),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Payment')->columns(4)->schema([
                TextEntry::make('public_id')->label('Payment')->fontFamily('mono'),
                TextEntry::make('paid_at')->label('Paid at')->dateTime('Y-m-d H:i:s T'),
                TextEntry::make('member')->label('Member')->placeholder('Deleted account')
                    ->state(fn (Payment $record): ?string => $record->user?->public_id)
                    ->url(fn (Payment $record): ?string => MemberRef::url($record->user_id)),
                TextEntry::make('product.code')->label('Product')->fontFamily('mono')->placeholder('—'),
                TextEntry::make('kind')->formatStateUsing(fn (string $state): string => ProductResource::KIND_LABELS[$state] ?? $state),
                TextEntry::make('quantity'),
                TextEntry::make('stars')->suffix(' ⭐'),
                TextEntry::make('currency'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'refunded' ? 'danger' : 'success'),
                TextEntry::make('refunded_stars')->label('Refunded Stars'),
                TextEntry::make('refunded_at')->label('Refunded at')->dateTime('Y-m-d H:i')->placeholder('—'),
                IconEntry::make('is_recurring')->label('Recurring')->boolean(),
                IconEntry::make('is_first_recurring')->label('First recurring charge')->boolean(),
                TextEntry::make('telegram_payment_charge_id')->label('Telegram charge ID')->fontFamily('mono')->copyable()->columnSpan(3),
            ]),
            Section::make('Order')
                ->visible(fn (Payment $record): bool => $record->order_id !== null)
                ->columns(4)
                ->schema([
                    TextEntry::make('order.public_id')->label('Order')->fontFamily('mono'),
                    TextEntry::make('order.status')->label('Order status')->badge(),
                    TextEntry::make('order.stars')->label('Order price')->suffix(' ⭐'),
                    TextEntry::make('order.price_id')->label('Price version')->prefix('#'),
                    TextEntry::make('order.quantity')->label('Order quantity'),
                    TextEntry::make('order.created_at')->label('Created')->dateTime('Y-m-d H:i'),
                    TextEntry::make('order.expires_at')->label('Expires')->dateTime('Y-m-d H:i'),
                    TextEntry::make('order.paid_at')->label('Order paid at')->dateTime('Y-m-d H:i')->placeholder('—'),
                ]),
            Section::make('Refund')
                ->visible(fn (Payment $record): bool => $record->refund !== null)
                ->columns(4)
                ->schema([
                    TextEntry::make('refund.stars')->label('Refunded Stars'),
                    TextEntry::make('refund.source')->label('Source')->formatStateUsing(fn (?string $state): ?string => $state === 'admin' ? 'Administrator' : ($state === 'telegram' ? 'Telegram' : $state)),
                    TextEntry::make('refund_admin')->label('By')->placeholder('—')
                        ->state(fn (Payment $record): ?string => static::adminName($record->refund?->admin_user_id)),
                    TextEntry::make('refund.created_at')->label('Recorded at')->dateTime('Y-m-d H:i'),
                    TextEntry::make('refund.reason')->label('Reason')->placeholder('—')->columnSpan(2),
                    TextEntry::make('refund_adjustments')->label('Adjustments (what was taken back)')->fontFamily('mono')->columnSpan(2)
                        ->state(fn (Payment $record): string => json_encode($record->refund?->adjustments ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                ]),
            Section::make('Financial audit')
                ->schema([
                    RepeatableEntry::make('financial_audit')->hiddenLabel()->placeholder('No entries')
                        ->state(fn (Payment $record) => FinancialAuditLog::query()->where('subject_type', 'Payment')->where('subject_id', $record->id)
                            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get())
                        ->table([TableColumn::make('When'), TableColumn::make('Action'), TableColumn::make('Administrator'), TableColumn::make('Details')])
                        ->schema([
                            TextEntry::make('created_at')->dateTime('Y-m-d H:i:s'),
                            TextEntry::make('action')->fontFamily('mono'),
                            TextEntry::make('admin_user_id')->placeholder('System')
                                ->formatStateUsing(fn (?int $state): ?string => static::adminName($state)),
                            TextEntry::make('metadata')->fontFamily('mono')
                                ->state(fn (FinancialAuditLog $record): string => json_encode($record->metadata ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
            'view' => ViewPayment::route('/{record}'),
        ];
    }

    /** Administrator name, looked up once per request (audit rows repeat the same few administrators). */
    public static function adminName(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $names = request()->attributes->get('lovmi.admin_names', []);
        if (! array_key_exists($id, $names)) {
            $names[$id] = AdminUser::query()->whereKey($id)->value('name');
            request()->attributes->set('lovmi.admin_names', $names);
        }

        return $names[$id];
    }
}
