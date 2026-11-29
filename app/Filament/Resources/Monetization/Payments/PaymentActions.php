<?php

namespace App\Filament\Resources\Monetization\Payments;

use App\Filament\Support\Access;
use App\Filament\Support\MonetizationAudit;
use App\Http\Controllers\Admin\ExportController;
use App\Models\Payment;
use App\Monetization\FinancialAudit;
use App\Monetization\Reconciliation;
use App\Monetization\RefundService;
use App\Services\AuditLogger;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class PaymentActions
{
    /** Columns of the CSV export. Never the Telegram user id or the identity hash. */
    public const EXPORT_COLUMNS = [
        'payment', 'paid_at_utc', 'member', 'product', 'kind', 'quantity', 'currency', 'stars', 'status',
        'refunded_stars', 'refunded_at_utc', 'telegram_payment_charge_id', 'is_recurring', 'is_first_recurring',
    ];

    public static function refund(): Action
    {
        $allowed = fn (Payment $record): bool => Access::can('payments.refund') && $record->status === 'paid';

        return Action::make('refund')
            ->label('Refund')
            ->icon(Heroicon::OutlinedReceiptRefund)
            ->color('danger')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading(fn (Payment $record): string => 'Refund '.$record->stars.' Stars?')
            ->modalDescription('The Stars are returned to the member through Telegram (refundStarPayment) and cannot be charged again. '
                .'Then the benefits of this payment are removed: Premium ends now if this payment funds the current period (an older renewal removes 30 days instead), an active boost is cancelled, '
                .'unused purchased likes or Super Likes are taken back. Used units cannot be taken back and are recorded.')
            ->modalSubmitActionLabel('Refund through Telegram')
            ->schema([Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(3)])
            ->action(function (Payment $record, array $data): void {
                $admin = Access::require('payments.view', 'payments.refund');
                $reason = trim((string) ($data['reason'] ?? ''));
                abort_if($reason === '', 422);
                // RefundService writes the financial audit trail (including a Telegram failure).
                $result = app(RefundService::class)->refund($record, $admin, $reason);
                MonetizationAudit::general('payment.refund', $record, ['result' => $result, 'stars' => $record->stars], $admin->id);

                match ($result) {
                    'refunded' => Notification::make()->title('Refunded: '.$record->stars.' Stars returned through Telegram.')->success()->send(),
                    'already_refunded' => Notification::make()->title('This payment was already refunded.')->info()->send(),
                    'telegram_failed' => Notification::make()->title('Telegram refused the refund. Nothing was changed.')
                        ->body('See the financial audit entries of this payment for Telegram\'s error.')->danger()->persistent()->send(),
                    default => Notification::make()->title('This payment cannot be refunded.')->warning()->send(),
                };
            });
    }

    /**
     * Writes the filtered table rows as CSV to private storage (constant memory: rows are read in
     * chunks and written to disk), then sends the browser to a signed download URL (payments.view).
     */
    public static function export(): Action
    {
        return Action::make('exportCsv')
            ->label('Export CSV')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(fn (): bool => Access::can('payments.view'))
            ->authorize(fn (): bool => Access::can('payments.view'))
            ->action(function (HasTable $livewire) {
                $admin = Access::require('payments.view');
                /** @var Builder $query */
                $query = $livewire->getFilteredTableQuery()->reorder()->with(['user:id,public_id', 'product:id,code']);
                $count = (clone $query)->count();
                app(AuditLogger::class)->log('payments.export', null, ['rows' => $count], $admin->id);
                app(FinancialAudit::class)->log('payments.export', null, ['rows' => $count], $admin->id);

                $file = (string) Str::uuid();
                $path = ExportController::DIR.'/'.$admin->id.'/'.$file.'.csv';
                Storage::disk('local')->makeDirectory(dirname($path));
                $out = fopen(Storage::disk('local')->path($path), 'w');
                fputcsv($out, self::EXPORT_COLUMNS);
                foreach ($query->lazyById(500) as $payment) {
                    fputcsv($out, array_map([self::class, 'cell'], static::exportRow($payment)));
                }
                fclose($out);

                return redirect()->to(URL::temporarySignedRoute('admin.exports.download', now()->addMinutes(10), ['file' => $file]));
            });
    }

    /** @return list<string|int|null> */
    public static function exportRow(Payment $payment): array
    {
        return [
            $payment->public_id, $payment->paid_at?->utc()->format('Y-m-d H:i:s'), $payment->user?->public_id, $payment->product?->code,
            $payment->kind, $payment->quantity, $payment->currency, $payment->stars, $payment->status, $payment->refunded_stars,
            $payment->refunded_at?->utc()->format('Y-m-d H:i:s'), $payment->telegram_payment_charge_id,
            $payment->is_recurring ? 1 : 0, $payment->is_first_recurring ? 1 : 0,
        ];
    }

    /** Spreadsheet formula injection guard. */
    public static function cell(string|int|null $value): string|int|null
    {
        return is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /** Pulls Telegram's Star transactions and compares them with our payments (payments.view + monetization.manage). */
    public static function reconcile(): Action
    {
        $allowed = fn (): bool => Access::can('payments.view') && Access::can('monetization.manage');

        return Action::make('reconcile')
            ->label('Run reconciliation')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalHeading('Run reconciliation with Telegram?')
            ->modalDescription('Reads Telegram\'s Star transactions. Payments we never recorded are processed through the normal payment path (and their benefits granted); '
                .'refunds made at Telegram are applied here. Payments of the last 30 days that Telegram does not list are reported.')
            ->action(function (): void {
                $admin = Access::require('payments.view', 'monetization.manage');
                if (! app(TelegramClient::class)->isConfigured()) {
                    Notification::make()->title('Telegram is not configured.')->body('The bot token is missing, so reconciliation cannot run.')->warning()->send();

                    return;
                }
                try {
                    $result = app(Reconciliation::class)->run();
                } catch (TelegramApiException $e) {
                    app(AuditLogger::class)->log('reconciliation.failed', null, ['code' => $e->errorCode], $admin->id);
                    Notification::make()->title('Reconciliation failed: Telegram returned an error.')
                        ->body(mb_substr(app(TelegramClient::class)->redact($e->description), 0, 200))->danger()->send();

                    return;
                }
                $missing = count($result['missing_at_telegram']);
                MonetizationAudit::general('reconciliation.run', null, [
                    'checked' => $result['checked'], 'recovered' => $result['recovered'], 'refunds_seen' => $result['refunds_seen'], 'missing' => $missing,
                ], $admin->id);
                Notification::make()->title('Reconciliation finished.')
                    ->body("Checked {$result['checked']} Telegram transactions, recovered {$result['recovered']} payments, applied {$result['refunds_seen']} refunds. "
                        .($missing > 0 ? "{$missing} recent payments are not listed by Telegram: ".implode(', ', array_slice($result['missing_at_telegram'], 0, 5)) : 'Nothing missing.'))
                    ->color($missing > 0 ? 'warning' : 'success')->persistent()->send();
            });
    }
}
