<?php

namespace App\Monetization;

use App\Enums\NotificationType;
use App\Models\AdminUser;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\Subscription;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Settings;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Premium subscriptions: Stars subscriptions (30-day periods renewed by Telegram) and complimentary
 * grants from the admin panel. Premium status itself is computed by Membership from these rows.
 * Expiry never touches profiles, matches or conversations.
 */
class SubscriptionService
{
    public function __construct(
        private readonly Balances $balances,
        private readonly FinancialAudit $audit,
        private readonly NotificationService $notifications,
        private readonly TelegramClient $telegram,
    ) {}

    /** First payment of a Stars subscription. Runs inside the payment transaction. */
    public function activate(Payment $payment, PaymentEvent $event, PaymentOrder $order): Subscription
    {
        $end = $this->periodEnd($event, now());

        $subscription = Subscription::query()->create([
            'user_id' => $order->user_id,
            'identity_hash' => $order->identity_hash,
            'product_id' => $order->product_id,
            'source' => 'stars',
            'status' => 'active',
            'telegram_payment_charge_id' => $payment->telegram_payment_charge_id,
            'auto_renew' => $event->is_recurring,
            'started_at' => now(),
            'current_period_end' => $end,
        ]);
        $this->grantPeriodCredits($subscription, $payment);
        $this->audit->log('subscription.activate', $subscription, ['payment_id' => $payment->id, 'until' => $end->toIso8601String()]);

        return $subscription;
    }

    /**
     * A renewal charge. Out-of-order or repeated events never shorten the period: the end only moves
     * forward to max(current end, Telegram's expiration date).
     */
    public function renew(Subscription $subscription, Payment $payment, PaymentEvent $event): Subscription
    {
        $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
        $base = $subscription->current_period_end->isFuture() ? $subscription->current_period_end : now();
        // A charge whose period Telegram says has already ended (a late or out-of-order event) adds nothing.
        $end = $event->subscription_expiration_date !== null && ! $event->subscription_expiration_date->isFuture()
            ? $subscription->current_period_end
            : $this->periodEnd($event, $base);
        if ($end->lt($subscription->current_period_end)) {
            $end = $subscription->current_period_end;
        }

        $renewing = $event->is_recurring && ! $event->is_first_recurring && in_array($subscription->status, ['active', 'cancelled', 'expired'], true);
        $subscription->update([
            // A renewal Telegram actually charged means renewal is on again (the member may have
            // re-enabled it in Telegram, which sends no update), so the bot's Cancel button works.
            'status' => $renewing ? 'active' : ($subscription->status === 'expired' ? 'active' : $subscription->status),
            'auto_renew' => $renewing ? true : $subscription->auto_renew,
            'cancelled_at' => $renewing ? null : $subscription->cancelled_at,
            'current_period_end' => $end,
            'ended_at' => null,
        ]);
        $this->grantPeriodCredits($subscription, $payment);
        $this->audit->log('subscription.renew', $subscription, ['payment_id' => $payment->id, 'until' => $end->toIso8601String()]);

        return $subscription;
    }

    /** A Stars subscription of this identity that still gives access or may renew (any order). */
    public function runningStars(string $identityHash): ?Subscription
    {
        return Subscription::query()->where('identity_hash', $identityHash)->where('source', 'stars')
            ->whereIn('status', ['active', 'cancelled'])->where('current_period_end', '>', now())->first();
    }

    /** The subscription behind an order (the order's first payment carries the subscription's charge id). */
    public function forOrder(PaymentOrder $order, ?string $exceptChargeId = null): ?Subscription
    {
        $charges = Payment::query()->where('order_id', $order->id)
            ->when($exceptChargeId, fn ($query) => $query->where('telegram_payment_charge_id', '!=', $exceptChargeId))
            ->pluck('telegram_payment_charge_id');

        return $charges->isEmpty() ? null : Subscription::query()->whereIn('telegram_payment_charge_id', $charges)->first();
    }

    /** Member turns renewal off (or on). Access continues until the end of the paid period. */
    public function setAutoRenew(User $user, bool $renew): string
    {
        $subscription = Subscription::query()->where('identity_hash', $user->identity_hash)->where('source', 'stars')
            ->whereIn('status', ['active', 'cancelled'])->where('current_period_end', '>', now())->orderByDesc('current_period_end')->first();
        if ($subscription === null || $subscription->telegram_payment_charge_id === null || $user->telegram_id === null) {
            return 'none';
        }
        if ($subscription->auto_renew === $renew) {
            return 'unchanged';
        }

        try {
            $this->telegram->editUserStarSubscription($user->telegram_id, $subscription->telegram_payment_charge_id, ! $renew);
        } catch (TelegramApiException $e) {
            report($e);

            return 'failed';
        }

        $this->markRenewal($subscription, $renew, 'member');

        return 'ok';
    }

    /** Telegram tells us the member cancelled renewal in their Telegram settings. */
    public function markRenewal(Subscription $subscription, bool $renew, string $by): void
    {
        $subscription->update($renew
            ? ['auto_renew' => true, 'status' => 'active', 'cancelled_at' => null]
            : ['auto_renew' => false, 'status' => 'cancelled', 'cancelled_at' => now()]);
        $this->audit->log($renew ? 'subscription.resume' : 'subscription.cancel', $subscription, ['by' => $by]);
    }

    public function grantComplimentary(User $user, int $days, AdminUser $admin, ?string $note): Subscription
    {
        return DB::transaction(function () use ($user, $days, $admin, $note) {
            $subscription = Subscription::query()->create([
                'user_id' => $user->id, 'identity_hash' => $user->identity_hash, 'source' => 'complimentary', 'status' => 'active',
                'auto_renew' => false, 'started_at' => now(), 'current_period_end' => now()->addDays($days),
                'granted_by_id' => $admin->id, 'note' => $note === null ? null : mb_substr($note, 0, 500),
            ]);
            $this->audit->log('subscription.grant', $subscription, ['days' => $days], $admin->id);
            $this->notifications->notify($user, NotificationType::Premium, 'premium-grant:'.$subscription->id, ['kind' => 'granted', 'until' => $subscription->current_period_end->utc()->format('Y-m-d')]);

            return $subscription;
        });
    }

    public function extend(Subscription $subscription, int $days, AdminUser $admin): void
    {
        DB::transaction(function () use ($subscription, $days, $admin) {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $base = $subscription->current_period_end->isFuture() ? $subscription->current_period_end : now();
            $subscription->update(['current_period_end' => $base->copy()->addDays($days), 'status' => $subscription->status === 'expired' ? 'active' : $subscription->status, 'ended_at' => null]);
            $this->audit->log('subscription.extend', $subscription, ['days' => $days, 'until' => $subscription->current_period_end->toIso8601String()], $admin->id);
        });
    }

    /** Only complimentary Premium can be revoked; paid Premium is ended through a refund. */
    public function revoke(Subscription $subscription, AdminUser $admin, string $reason): bool
    {
        if ($subscription->source !== 'complimentary') {
            return false;
        }

        return DB::transaction(function () use ($subscription, $admin, $reason) {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            if ($subscription->status === 'revoked') {
                return false;
            }
            $subscription->update(['status' => 'revoked', 'current_period_end' => now(), 'ended_at' => now()]);
            // The free-text reason goes to the general audit log (by the panel), not the analyst-readable financial trail.
            $subscription->update(['note' => mb_substr(trim(($subscription->note ? $subscription->note."\n" : '').'Revoked: '.$reason), 0, 500)]);
            $this->audit->log('subscription.revoke', $subscription, ['reason_given' => trim($reason) !== ''], $admin->id);

            return true;
        });
    }

    /** Housekeeping: mark subscriptions whose access has ended. Premium checks never depend on this. */
    public function expireDue(): int
    {
        $grace = now()->subHours((int) config('lovmi.monetization.renewal_grace_hours', 12));
        $due = Subscription::query()->whereIn('status', ['active', 'cancelled'])
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', 'cancelled')->where('current_period_end', '<=', now()))
                ->orWhere(fn ($q) => $q->where('status', 'active')->where(fn ($w) => $w->where('auto_renew', false)->orWhere('source', 'complimentary'))->where('current_period_end', '<=', now()))
                ->orWhere(fn ($q) => $q->where('status', 'active')->where('auto_renew', true)->where('current_period_end', '<=', $grace)))
            ->limit(500)->get();

        foreach ($due as $subscription) {
            $subscription->update(['status' => 'expired', 'ended_at' => now()]);
            $this->audit->log('subscription.expire', $subscription);
            if ($subscription->user_id && ! app(Membership::class)->isPremium($subscription->identity_hash)) {
                $this->notifications->notify($subscription->user_id, NotificationType::Premium, 'premium-expired:'.$subscription->id, ['kind' => 'expired']);
            }
        }

        return $due->count();
    }

    /** Monthly benefits (boost credits), granted once per paid period. */
    private function grantPeriodCredits(Subscription $subscription, Payment $payment): void
    {
        $credits = app(Settings::class)->int('premium.monthly_boost_credits');
        if ($credits > 0) {
            $this->balances->credit($subscription->identity_hash, 'boost_credits', $credits, 'premium_monthly', $payment->id, 'premium-credit:'.$payment->id);
        }
    }

    private function periodEnd(PaymentEvent $event, CarbonInterface $base): CarbonInterface
    {
        if ($event->subscription_expiration_date !== null && $event->subscription_expiration_date->isFuture()) {
            return $event->subscription_expiration_date;
        }

        return $base->copy()->addDays((int) config('lovmi.monetization.subscription_days', 30));
    }
}
