<?php

namespace App\Monetization;

use App\Enums\NotificationType;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\IdentityLock;
use App\Services\Metrics;
use App\Services\NotificationService;
use App\Telegram\TelegramClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The whole Telegram Stars payment lifecycle on the server side.
 *
 * Nothing is ever granted from a button press or an invoice: only a successful_payment from
 * Telegram (or the same charge found by reconciliation) that matches a signed order, the order's
 * member, the order's exact amount and currency XTR. Every event is stored in payment_events first
 * (unique per charge), then processed in one transaction, so duplicates are no-ops and an
 * interrupted run can be retried safely.
 */
class PaymentProcessor
{
    public function __construct(
        private readonly Features $features,
        private readonly SubscriptionService $subscriptions,
        private readonly BoostService $boosts,
        private readonly Balances $balances,
        private readonly RefundService $refunds,
        private readonly FinancialAudit $audit,
        private readonly NotificationService $notifications,
        private readonly TelegramClient $telegram,
        private readonly Metrics $metrics,
    ) {}

    // --- pre-checkout ----------------------------------------------------------------------------

    /** Must answer within 10 seconds. Returns the error key or null when approved. */
    public function preCheckout(array $query): ?string
    {
        $error = $this->validatePreCheckout($query);
        $locale = User::query()->where('telegram_id', $query['from']['id'] ?? 0)->value('locale') ?? config('lovmi.fallback_locale');

        $this->telegram->answerPreCheckoutQuery((string) $query['id'], $error === null, $error ? __('bot.payments.precheckout_'.$error, [], $locale) : null);
        $this->metrics->increment($error === null ? 'precheckout_ok' : 'precheckout_rejected');

        return $error;
    }

    private function validatePreCheckout(array $query): ?string
    {
        if (! $this->features->checkoutAllowed()) {
            return 'paused';
        }
        if (($query['currency'] ?? null) !== 'XTR') {
            return 'invalid';
        }
        $publicId = InvoicePayload::parse($query['invoice_payload'] ?? null);
        $order = $publicId ? PaymentOrder::query()->where('public_id', $publicId)->first() : null;
        if ($order === null || (int) ($query['from']['id'] ?? 0) !== (int) $order->telegram_user_id) {
            return 'invalid';
        }
        if ((int) ($query['total_amount'] ?? -1) !== (int) $order->stars) {
            return 'invalid';
        }
        if ($order->status !== 'created' || $order->expires_at->isPast()) {
            return 'expired';
        }
        $user = User::query()->find($order->user_id);
        if ($user === null || ! $user->isMember()) {
            return 'not_allowed';
        }
        // Two invoices opened at once must not become two parallel monthly charges.
        if ($order->kind === 'subscription' && $order->identity_hash && ($this->subscriptions->runningStars($order->identity_hash) !== null
            || $this->subscriptions->pendingStarsCheckout($order->identity_hash, $order->id))) {
            return 'invalid';
        }
        if ($order->kind === 'subscription' && $order->identity_hash) {
            // The first subscription checkout approved closes the member's other open subscription
            // orders, so two invoices can never both be paid (even before the first payment arrives).
            $won = DB::transaction(function () use ($order) {
                IdentityLock::acquire($order->identity_hash);
                if (PaymentOrder::query()->whereKey($order->id)->where('status', 'created')->doesntExist()) {
                    return false;
                }
                // Approved checkouts of other orders block this one (their payment may still be queued).
                if ($this->subscriptions->pendingStarsCheckout($order->identity_hash, $order->id)) {
                    return false;
                }
                PaymentOrder::query()->where('identity_hash', $order->identity_hash)->where('kind', 'subscription')
                    ->where('status', 'created')->where('id', '!=', $order->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                PaymentOrder::query()->whereKey($order->id)->update(['checkout_approved_at' => now()]);

                return true;
            });
            if (! $won) {
                return 'expired';
            }
        }

        return null;
    }

    // --- successful payment ----------------------------------------------------------------------

    /** Stores the payment in the inbox (idempotent by charge id) and processes it. */
    public function receivePayment(array $payment, int $telegramUserId): ?PaymentEvent
    {
        $charge = (string) ($payment['telegram_payment_charge_id'] ?? '');
        if ($charge === '' || strlen($charge) > 200) {
            // No Telegram user id in logs (personal data): the charge id length is enough to diagnose.
            Log::warning('payment.malformed_successful_payment', ['charge_id_length' => strlen($charge)]);

            return null;
        }

        DB::table('payment_events')->insertOrIgnore([
            'type' => 'payment',
            'event_key' => 'pay:'.$charge,
            'telegram_user_id' => $telegramUserId,
            'invoice_payload' => mb_substr((string) ($payment['invoice_payload'] ?? ''), 0, 128),
            'currency' => mb_substr((string) ($payment['currency'] ?? ''), 0, 8),
            'total_amount' => max(0, (int) ($payment['total_amount'] ?? 0)),
            'telegram_payment_charge_id' => $charge,
            'is_recurring' => (bool) ($payment['is_recurring'] ?? false),
            'is_first_recurring' => (bool) ($payment['is_first_recurring'] ?? false),
            'subscription_expiration_date' => isset($payment['subscription_expiration_date']) && is_int($payment['subscription_expiration_date'])
                ? date('Y-m-d H:i:s', $payment['subscription_expiration_date']) : null,
            'status' => 'received',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $event = PaymentEvent::query()->where('event_key', 'pay:'.$charge)->firstOrFail();
        $this->process($event);

        return $event->fresh();
    }

    /** Processes one inbox event. Safe to call repeatedly (retries, sweeper, reconciliation). */
    public function process(PaymentEvent $event): string
    {
        try {
            return DB::transaction(fn () => $this->processLocked($event));
        } catch (Throwable $e) {
            PaymentEvent::query()->whereKey($event->id)->where('status', '!=', 'processed')->update([
                'status' => 'failed', 'error' => mb_substr($e::class, 0, 190), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now(),
            ]);
            Log::error('payment.processing_failed', ['event_id' => $event->id, 'exception' => $e::class]);
            $this->metrics->increment('payment_processing_failed');

            return 'failed';
        }
    }

    private function processLocked(PaymentEvent $event): string
    {
        // One lock per charge, taken first by both the payment and the refund path (an advisory lock
        // exists even before the pay: row does), so the two can never wait on each other's event rows.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['lovmi:charge:'.$event->telegram_payment_charge_id]);
        $event = PaymentEvent::query()->lockForUpdate()->findOrFail($event->id);
        // Settled: processed, refunded from the admin panel, or being refunded right now.
        if (in_array($event->status, ['processed', 'refunded', 'refunding'], true)) {
            return 'duplicate';
        }
        if ($event->type === 'refund') {
            return $this->processRefundEvent($event);
        }

        // Already recorded (e.g. by reconciliation): nothing more to grant.
        if (Payment::query()->where('telegram_payment_charge_id', $event->telegram_payment_charge_id)->exists()) {
            return $this->finish($event, 'processed', null, 'duplicate');
        }

        $publicId = InvoicePayload::parse($event->invoice_payload);
        $order = $publicId ? PaymentOrder::query()->where('public_id', $publicId)->lockForUpdate()->first() : null;

        $problem = match (true) {
            $event->currency !== 'XTR' => 'wrong_currency',
            $order === null => 'unknown_order',
            (int) $order->telegram_user_id !== (int) $event->telegram_user_id => 'wrong_member',
            (int) $order->stars !== (int) $event->total_amount => 'wrong_amount',
            default => null,
        };
        if ($problem !== null) {
            // Money was taken but nothing matches: never grant; leave it for reconciliation / refund.
            $this->audit->log('payment.unmatched', $event, ['problem' => $problem, 'stars' => $event->total_amount]);
            $this->metrics->increment('payments_unmatched');
            // Telegram already refunded this charge (its refund event arrived first): nothing is left to decide.
            $refundEvent = PaymentEvent::query()->where('event_key', 'refund:'.$event->telegram_payment_charge_id)
                ->whereIn('status', ['received', 'unmatched', 'failed'])->lockForUpdate()->first();
            if ($refundEvent !== null) {
                $this->finish($refundEvent, 'processed', null, 'refunded');

                return $this->finish($event, 'refunded', $problem, 'unmatched');
            }

            return $this->finish($event, 'unmatched', $problem, 'unmatched');
        }

        $isRenewal = $event->is_recurring && ! $event->is_first_recurring && $order->kind === 'subscription';

        $payment = Payment::query()->create([
            'public_id' => Str::lower(Str::random(16)),
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'identity_hash' => $order->identity_hash,
            'telegram_user_id' => $event->telegram_user_id,
            'product_id' => $order->product_id,
            'kind' => $order->kind,
            'quantity' => $order->quantity,
            'currency' => 'XTR',
            'stars' => $event->total_amount,
            'telegram_payment_charge_id' => $event->telegram_payment_charge_id,
            'is_recurring' => $event->is_recurring,
            'is_first_recurring' => $event->is_first_recurring,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        // A payment for an order that has meanwhile expired is still honoured: the money was taken.
        if ($order->status !== 'paid') {
            $order->update(['status' => 'paid', 'paid_at' => now()]);
        }

        $this->fulfil($payment, $event, $order, $isRenewal);

        // Telegram's refund for this charge arrived before the payment could be processed: apply it now,
        // so a refunded charge never keeps its benefit.
        $earlyRefund = PaymentEvent::query()->where('event_key', 'refund:'.$event->telegram_payment_charge_id)
            ->whereIn('status', ['received', 'unmatched', 'failed'])->lockForUpdate()->first();
        if ($earlyRefund !== null) {
            $this->refunds->apply($payment, 'telegram', null, 'Refunded through Telegram (refund arrived first).');
            $this->finish($earlyRefund, 'processed', null, 'refunded');
        }
        $this->audit->log($isRenewal ? 'payment.renewal' : 'payment.received', $payment, ['order' => $order->public_id, 'stars' => $payment->stars, 'kind' => $payment->kind]);
        $this->metrics->increment('payments_received');
        $this->metrics->increment('stars_received', $payment->stars);

        if ($order->user_id) {
            $this->notifications->notify($order->user_id, NotificationType::Premium, 'payment:'.$payment->id, [
                'kind' => $isRenewal ? 'renewed' : 'paid_'.$order->kind, 'quantity' => $order->quantity, 'stars' => $payment->stars,
            ]);
        }

        return $this->finish($event, 'processed', null, 'granted');
    }

    private function fulfil(Payment $payment, PaymentEvent $event, PaymentOrder $order, bool $isRenewal): void
    {
        $user = User::query()->find($order->user_id);

        switch ($order->kind) {
            case 'subscription':
                if ($order->identity_hash === null) {
                    $this->audit->log('payment.unfulfillable', $payment, ['reason' => 'identity_forgotten']);
                    break;
                }
                // Any earlier charge for this order means the subscription exists already. This also
                // covers events arriving out of order (a renewal recorded before the first payment).
                $existing = $this->subscriptions->forOrder($order, exceptChargeId: $payment->telegram_payment_charge_id);
                if ($existing === null) {
                    $other = $this->subscriptions->runningStars($order->identity_hash);
                    $new = $this->subscriptions->activate($payment, $event, $order);
                    if ($other !== null && $other->id !== $new->id) {
                        // A second Telegram subscription slipped through: the member keeps what they paid
                        // for, but it never renews, and it is flagged for a refund decision.
                        $this->subscriptions->stopRenewalAtTelegram($new, (int) $event->telegram_user_id);
                        $this->audit->log('payment.duplicate_subscription', $payment, ['other_subscription' => $other->id, 'new_subscription' => $new->id]);
                    }
                } else {
                    if ($event->is_first_recurring) {
                        // editUserStarSubscription needs the subscription's first charge id.
                        $existing->update(['telegram_payment_charge_id' => $payment->telegram_payment_charge_id]);
                    }
                    $this->subscriptions->renew($existing, $payment, $event);
                }
                break;
            case 'boost':
                if ($user !== null && $user->isMember()) {
                    $this->boosts->activate($user, $order->quantity, 'purchase', $payment->id);
                } else {
                    // Account gone: the boost cannot be applied; recorded for a refund decision.
                    $this->audit->log('payment.unfulfillable', $payment, ['reason' => 'account_missing']);
                }
                break;
            case 'super_likes':
            case 'extra_likes':
                if ($order->identity_hash) {
                    $this->balances->credit($order->identity_hash, $order->kind, $order->quantity, 'purchase', $payment->id, 'purchase:'.$payment->id);
                } else {
                    $this->audit->log('payment.unfulfillable', $payment, ['reason' => 'identity_forgotten']);
                }
                break;
        }
    }

    // --- refunds and subscription updates from Telegram --------------------------------------------

    public function receiveRefund(array $refund, int $telegramUserId): void
    {
        $charge = (string) ($refund['telegram_payment_charge_id'] ?? '');
        if ($charge === '') {
            return;
        }
        DB::table('payment_events')->insertOrIgnore([
            'type' => 'refund', 'event_key' => 'refund:'.$charge, 'telegram_user_id' => $telegramUserId,
            'invoice_payload' => mb_substr((string) ($refund['invoice_payload'] ?? ''), 0, 128),
            'currency' => mb_substr((string) ($refund['currency'] ?? ''), 0, 8), 'total_amount' => max(0, (int) ($refund['total_amount'] ?? 0)),
            'telegram_payment_charge_id' => $charge, 'status' => 'received', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->process(PaymentEvent::query()->where('event_key', 'refund:'.$charge)->firstOrFail());
    }

    private function processRefundEvent(PaymentEvent $event): string
    {
        $payment = Payment::query()->where('telegram_payment_charge_id', $event->telegram_payment_charge_id)->first();
        $payEvent = $payment === null ? PaymentEvent::query()->where('event_key', 'pay:'.$event->telegram_payment_charge_id)->lockForUpdate()->first() : null;
        if ($payEvent !== null && in_array($payEvent->status, ['unmatched', 'refunded', 'refunding'], true)) {
            // The refund of a charge that was never granted (refunded from the admin panel or by Telegram):
            // nothing to take back, and nothing left needing attention.
            if ($payEvent->status === 'unmatched') {
                $payEvent->update(['status' => 'refunded', 'processed_at' => now()]);
            }

            return $this->finish($event, 'processed', null, 'refunded');
        }
        if ($payment === null) {
            return $this->finish($event, 'unmatched', 'unknown_payment', 'unmatched');
        }
        $this->refunds->apply($payment, 'telegram', null, 'Refunded through Telegram.');

        return $this->finish($event, 'processed', null, 'refunded');
    }

    /** Update.subscription (Bot API 10.2+): the member cancelled renewal in Telegram. */
    public function subscriptionUpdated(array $update): void
    {
        $publicId = InvoicePayload::parse($update['invoice_payload'] ?? null);
        $order = $publicId ? PaymentOrder::query()->where('public_id', $publicId)->first() : null;
        $subscription = $order ? $this->subscriptions->forOrder($order) : null;
        if ($subscription === null || (int) ($update['user']['id'] ?? 0) !== (int) $order->telegram_user_id) {
            return;
        }
        if (($update['state'] ?? null) === 'canceled' && $subscription->auto_renew) {
            $this->subscriptions->markRenewal($subscription, false, 'telegram');
        }
    }

    // --- recovery ----------------------------------------------------------------------------------

    /** Retries inbox events whose processing was interrupted. */
    public function retryPending(): int
    {
        $events = PaymentEvent::query()->whereIn('status', ['received', 'failed'])->where('attempts', '<', 10)
            ->where('updated_at', '<', now()->subMinute())->limit(200)->get();
        foreach ($events as $event) {
            $this->process($event);
        }

        return $events->count();
    }

    private function finish(PaymentEvent $event, string $status, ?string $error, string $result): string
    {
        $event->update(['status' => $status, 'error' => $error, 'processed_at' => now(), 'attempts' => $event->attempts + 1]);

        return $result;
    }
}
