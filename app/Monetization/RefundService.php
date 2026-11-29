<?php

namespace App\Monetization;

use App\Enums\NotificationType;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Subscription;
use App\Services\NotificationService;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Illuminate\Support\Facades\DB;

/**
 * Refunds: the Stars go back through Telegram (refundStarPayment) and the benefits the payment
 * granted are taken back. Applying a refund is idempotent (one refunds row per payment), so the
 * admin action and Telegram's refunded_payment message can both arrive without double effects.
 */
class RefundService
{
    private const SUBSCRIPTION_PERIOD_SECONDS = 2592000;

    public function __construct(
        private readonly TelegramClient $telegram,
        private readonly Balances $balances,
        private readonly BoostService $boosts,
        private readonly FinancialAudit $audit,
        private readonly NotificationService $notifications,
    ) {}

    /** @return string 'refunded' | 'already_refunded' | 'telegram_failed' | 'not_refundable' */
    public function refund(Payment $payment, AdminUser $admin, string $reason): string
    {
        $payment = Payment::query()->find($payment->id);
        if ($payment === null || $payment->status !== 'paid') {
            return $payment?->status === 'refunded' ? 'already_refunded' : 'not_refundable';
        }
        if ($payment->telegram_user_id === null) {
            return 'not_refundable';
        }

        try {
            // Stars first: only once Telegram has returned them are the benefits taken back.
            $this->telegram->refundStarPayment((int) $payment->telegram_user_id, $payment->telegram_payment_charge_id);
        } catch (TelegramApiException $e) {
            $this->audit->log('refund.telegram_failed', $payment, ['code' => $e->errorCode, 'description' => mb_substr($e->description, 0, 150)], $admin->id);

            return 'telegram_failed';
        }

        $this->apply($payment, 'admin', $admin, $reason);

        return 'refunded';
    }

    /** Records the refund and takes back what the payment granted. Idempotent. */
    public function apply(Payment $payment, string $source, ?AdminUser $admin, ?string $reason): void
    {
        DB::transaction(function () use ($payment, $source, $admin, $reason) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            if (Refund::query()->where('payment_id', $payment->id)->exists()) {
                return;
            }

            $adjustments = match ($payment->kind) {
                'subscription' => $this->revokeSubscription($payment),
                'boost' => ['boosts_cancelled' => $this->boosts->cancelForPayment($payment->id)],
                'super_likes', 'extra_likes' => $this->revokeBalance($payment),
                default => [],
            };

            $payment->update(['status' => 'refunded', 'refunded_stars' => $payment->stars, 'refunded_at' => now()]);
            if ($payment->order_id && ! $payment->is_recurring) {
                DB::table('payment_orders')->where('id', $payment->order_id)->update(['status' => 'refunded', 'updated_at' => now()]);
            }
            Refund::query()->create([
                'payment_id' => $payment->id, 'stars' => $payment->stars, 'source' => $source,
                'reason' => $reason === null ? null : mb_substr($reason, 0, 500), 'admin_user_id' => $admin?->id,
                'adjustments' => $adjustments, 'created_at' => now(),
            ]);
            $this->audit->log('refund.applied', $payment, ['source' => $source, 'stars' => $payment->stars, 'adjustments' => $adjustments], $admin?->id);

            if ($payment->user_id) {
                $this->notifications->notify($payment->user_id, NotificationType::Premium, 'refund:'.$payment->id, ['kind' => 'refunded', 'stars' => $payment->stars]);
            }
        });
    }

    /**
     * A refunded subscription payment takes back one paid period and its monthly credits. When it is the
     * payment funding the current period, the subscription ends now. When a later, unrefunded renewal
     * funds the current period, only one period (30 days) is removed from its end, so the member keeps
     * the rest of what that later payment bought.
     */
    private function revokeSubscription(Payment $payment): array
    {
        $chargeIds = Payment::query()->where('order_id', $payment->order_id)->pluck('telegram_payment_charge_id');
        $subscription = Subscription::query()->whereIn('telegram_payment_charge_id', $chargeIds)->lockForUpdate()->first();
        $result = [];

        // Which charge funds the current period is decided by Telegram's period end of each charge
        // (events may be recorded out of order); the record order is only the fallback.
        $periodEnd = fn (Payment $p) => DB::table('payment_events')->where('event_key', 'pay:'.$p->telegram_payment_charge_id)->value('subscription_expiration_date');
        $mine = $periodEnd($payment);
        $laterPaid = $payment->order_id !== null && Payment::query()->where('order_id', $payment->order_id)
            ->where('id', '!=', $payment->id)->where('status', '!=', 'refunded')->get()
            ->contains(function (Payment $other) use ($payment, $periodEnd, $mine): bool {
                $theirs = $periodEnd($other);

                return $mine !== null && $theirs !== null ? strtotime((string) $theirs) > strtotime((string) $mine) : $other->id > $payment->id;
            });
        if ($subscription !== null && $laterPaid && in_array($subscription->status, ['active', 'cancelled'], true)) {
            $shortened = $subscription->current_period_end->copy()->subSeconds(self::SUBSCRIPTION_PERIOD_SECONDS);
            if ($shortened->isFuture()) {
                $subscription->update(['current_period_end' => $shortened]);
                $result['period_shortened_to'] = $shortened->toIso8601String();
                $subscription = null; // Still running: no ending and no Telegram cancellation.
            }
        }

        if ($subscription !== null && in_array($subscription->status, ['active', 'cancelled'], true)) {
            $subscription->update(['status' => 'refunded', 'auto_renew' => false, 'current_period_end' => now(), 'ended_at' => now()]);
            $result['subscription_ended'] = $subscription->id;
            // Stop future renewals at Telegram too (best effort; the subscription is already ended here).
            if ($subscription->telegram_payment_charge_id && $payment->telegram_user_id) {
                try {
                    $this->telegram->editUserStarSubscription((int) $payment->telegram_user_id, $subscription->telegram_payment_charge_id, true);
                } catch (TelegramApiException) {
                    $result['telegram_cancel'] = 'failed';
                }
            }
        }

        $granted = (int) DB::table('balance_ledger')->where('idempotency_key', 'premium-credit:'.$payment->id)->value('delta');
        if ($granted > 0 && $payment->identity_hash) {
            $result['boost_credits_taken_back'] = $this->balances->debitUpTo($payment->identity_hash, 'boost_credits', $granted, 'refund', $payment->id);
        }

        return $result;
    }

    /** Takes back the purchased units; ones already used cannot be taken back and are recorded. */
    private function revokeBalance(Payment $payment): array
    {
        if ($payment->identity_hash === null) {
            return ['taken_back' => 0, 'already_used' => $payment->quantity];
        }
        $taken = $this->balances->debitUpTo($payment->identity_hash, $payment->kind, $payment->quantity, 'refund', $payment->id);

        return ['taken_back' => $taken, 'already_used' => $payment->quantity - $taken];
    }
}
