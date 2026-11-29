<?php

namespace App\Monetization;

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Telegram\TelegramClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Compares Telegram's Star transactions with our payments. Incoming invoice payments we never
 * recorded (e.g. the update was lost) are fed through the normal inbox → processor path, so they
 * are validated exactly like a live payment. Payments we hold that Telegram does not list are reported.
 */
class Reconciliation
{
    public function __construct(private readonly TelegramClient $telegram, private readonly PaymentProcessor $processor, private readonly FinancialAudit $audit) {}

    /** Where the previous run stopped (getStarTransactions lists oldest first; offset = transactions to skip). */
    public const CURSOR_KEY = 'lovmi:reconcile:offset';

    /** Transactions re-read before the cursor on every run, so late refunds of recent payments are seen. */
    private const OVERLAP = 500;

    /** @return array{checked: int, recovered: int, refunds_seen: int, missing_at_telegram: list<string>} */
    public function run(int $maxPages = 50): array
    {
        $seen = [];
        $recovered = 0;
        $refundsSeen = 0;
        $checked = 0;
        $oldestSeen = null;
        $start = max(0, (int) cache()->get(self::CURSOR_KEY, 0) - self::OVERLAP);
        $offset = $start;

        for ($page = 0; $page < $maxPages; $page++, $offset += 100) {
            $transactions = $this->telegram->getStarTransactions($offset, 100);
            foreach ($transactions as $tx) {
                $checked++;
                if (isset($tx['date']) && is_int($tx['date'])) {
                    $oldestSeen = $oldestSeen === null ? $tx['date'] : min($oldestSeen, $tx['date']);
                }
                $id = (string) ($tx['id'] ?? '');
                $source = $tx['source'] ?? null;
                $receiver = $tx['receiver'] ?? null;

                // Incoming payment from a member.
                if (is_array($source) && ($source['type'] ?? null) === 'user' && ($source['transaction_type'] ?? 'invoice_payment') === 'invoice_payment') {
                    $seen[$id] = true;
                    if (! Payment::query()->where('telegram_payment_charge_id', $id)->exists()) {
                        $period = (int) ($source['subscription_period'] ?? 0);
                        $orderId = ($publicId = InvoicePayload::parse($source['invoice_payload'] ?? null))
                            ? PaymentOrder::query()->where('public_id', $publicId)->value('id') : null;
                        // First charge of a subscription when no other charge of the order is known yet;
                        // the period ends one subscription_period after the transaction date.
                        $isFirst = $period > 0 && ($orderId === null || ! Payment::query()->where('order_id', $orderId)->exists());
                        $expires = $period > 0 && isset($tx['date']) && is_int($tx['date']) ? date('Y-m-d H:i:s', $tx['date'] + $period) : null;
                        DB::table('payment_events')->insertOrIgnore([
                            'type' => 'payment', 'event_key' => 'pay:'.$id, 'telegram_user_id' => (int) ($source['user']['id'] ?? 0),
                            'invoice_payload' => mb_substr((string) ($source['invoice_payload'] ?? ''), 0, 128), 'currency' => 'XTR',
                            'total_amount' => (int) ($tx['amount'] ?? 0), 'telegram_payment_charge_id' => $id,
                            'is_recurring' => $period > 0, 'is_first_recurring' => $isFirst, 'subscription_expiration_date' => $expires,
                            'status' => 'received', 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $event = PaymentEvent::query()->where('event_key', 'pay:'.$id)->first();
                        // Only new or interrupted events: unmatched ones wait for an admin decision and
                        // refunded ones are settled, so they are never re-run automatically.
                        if ($event && in_array($event->status, ['received', 'failed'], true) && $this->processor->process($event) === 'granted') {
                            $recovered++;
                        }
                    }
                }

                // Outgoing refund to a member (id equals the original charge).
                if (is_array($receiver) && ($receiver['type'] ?? null) === 'user' && $id !== '') {
                    $payment = Payment::query()->where('telegram_payment_charge_id', $id)->where('status', 'paid')->first();
                    if ($payment) {
                        $refundsSeen++;
                        app(RefundService::class)->apply($payment, 'telegram', null, 'Found refunded during reconciliation.');
                    }
                }
            }
            if (count($transactions) < 100) {
                $offset += count($transactions);
                break;
            }
        }
        cache()->forever(self::CURSOR_KEY, $offset);
        $reachedEnd = isset($transactions) && count($transactions) < 100;

        // Only payments inside the window this run actually read can be reported as missing.
        $since = $start === 0 ? now()->subDays(30) : ($oldestSeen !== null ? Carbon::createFromTimestamp($oldestSeen)->max(now()->subDays(30)) : now());
        // Only a run that read up to the newest transaction can tell that a recent payment is missing.
        $missing = ! $reachedEnd ? [] : Payment::query()->where('paid_at', '>', $since)->pluck('telegram_payment_charge_id')
            ->reject(fn (string $charge) => isset($seen[$charge]))->values()->all();

        $result = ['checked' => $checked, 'recovered' => $recovered, 'refunds_seen' => $refundsSeen, 'missing_at_telegram' => $missing];
        $this->audit->log('reconciliation.run', null, ['checked' => $checked, 'recovered' => $recovered, 'refunds_seen' => $refundsSeen, 'missing' => count($missing)]);

        return $result;
    }
}
