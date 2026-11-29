<?php

namespace App\Filament\Resources\Monetization\PaymentEvents;

use App\Filament\Resources\Monetization\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Support\Access;
use App\Models\PaymentEvent;
use App\Monetization\FinancialAudit;
use App\Services\AuditLogger;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Telegram payment inbox events that still need attention (received, unmatched, failed), for investigation
 * (payments.view). Read-only. The Telegram user id and the invoice payload are not shown.
 */
class PaymentEventResource extends Resource
{
    protected static ?string $model = PaymentEvent::class;

    protected static ?string $slug = 'payment-events';

    protected static ?string $navigationLabel = 'Payment events';

    protected static ?string $pluralModelLabel = 'payment events';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?int $navigationSort = 6;

    protected static bool $isGloballySearchable = false;

    public const OPEN_STATUSES = ['received' => 'Received (not processed yet)', 'unmatched' => 'Unmatched', 'failed' => 'Failed'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', array_keys(self::OPEN_STATUSES)))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('created_at')->label('Received')->dateTime('Y-m-d H:i:s'),
                TextColumn::make('type')->badge(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => self::OPEN_STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'failed' => 'danger',
                        'unmatched' => 'warning',
                        default => 'info',
                    }),
                TextColumn::make('total_amount')->label('Amount')->formatStateUsing(fn (PaymentEvent $record): string => $record->total_amount.' '.$record->currency),
                TextColumn::make('telegram_payment_charge_id')->label('Charge ID')->fontFamily('mono')->placeholder('—')->limit(20)->copyable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('telegram_payment_charge_id', trim($search))),
                IconColumn::make('is_recurring')->label('Recurring')->boolean(),
                TextColumn::make('attempts')->numeric(),
                TextColumn::make('error')->placeholder('—')->wrap(),
                TextColumn::make('processed_at')->label('Processed')->dateTime('Y-m-d H:i')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::OPEN_STATUSES),
                SelectFilter::make('type')->options(['payment' => 'Payment', 'refund' => 'Refund']),
            ])
            ->recordUrl(null)
            ->recordActions([static::refundUnmatched()])
            ->toolbarActions([]);
    }

    /**
     * Stars that were charged but match no order (forged/unknown payload, wrong amount or member, an order
     * signed with a retired key) can only be returned to the payer: nothing was granted for them.
     */
    public static function refundUnmatched(): Action
    {
        $allowed = fn (PaymentEvent $record): bool => Access::can('payments.view') && Access::can('payments.refund')
            && $record->type === 'payment' && $record->status === 'unmatched' && $record->telegram_user_id && $record->telegram_payment_charge_id;

        return Action::make('refundUnmatched')
            ->label('Refund')
            ->icon(Heroicon::OutlinedReceiptRefund)
            ->color('danger')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading(fn (PaymentEvent $record): string => 'Refund '.$record->total_amount.' Stars?')
            ->modalDescription('This payment matched no order and nothing was granted for it. The Stars are returned to the payer through Telegram (refundStarPayment).')
            ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(3)])
            ->action(function (PaymentEvent $record, array $data): void {
                $admin = Access::require('payments.view', 'payments.refund');
                abort_if(trim((string) ($data['reason'] ?? '')) === '', 422);
                // Claim the event first ('refunding' is final for the processor and reconciliation), so a
                // second administrator or the sweeper cannot act on it while Telegram is called.
                $claimed = PaymentEvent::query()->whereKey($record->id)->where('type', 'payment')->where('status', 'unmatched')
                    ->update(['status' => 'refunding', 'updated_at' => now()]);
                if ($claimed !== 1) {
                    Notification::make()->title('This event changed in the meantime. Nothing was refunded.')->warning()->send();

                    return;
                }
                $event = PaymentEvent::query()->findOrFail($record->id);
                try {
                    app(TelegramClient::class)->refundStarPayment((int) $event->telegram_user_id, (string) $event->telegram_payment_charge_id);
                } catch (TelegramApiException $e) {
                    PaymentEvent::query()->whereKey($event->id)->where('status', 'refunding')->update(['status' => 'unmatched', 'updated_at' => now()]);
                    app(FinancialAudit::class)->log('payment.unmatched_refund_failed', $event, ['code' => $e->errorCode], $admin->id);
                    Notification::make()->title('Telegram refused the refund. Nothing was changed.')->body($e->description)->danger()->persistent()->send();

                    return;
                }
                PaymentEvent::query()->whereKey($event->id)->where('status', 'refunding')->update(['status' => 'refunded', 'processed_at' => now(), 'updated_at' => now()]);
                app(FinancialAudit::class)->log('payment.unmatched_refunded', $event, ['stars' => $event->total_amount], $admin->id);
                app(AuditLogger::class)->log('payment.unmatched_refunded', $event, ['stars' => $event->total_amount, 'reason' => mb_substr(trim((string) $data['reason']), 0, 200)], $admin->id);
                Notification::make()->title('Refunded: '.$event->total_amount.' Stars returned through Telegram.')->success()->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentEvents::route('/'),
        ];
    }
}
