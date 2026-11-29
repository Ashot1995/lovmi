<?php

namespace App\Monetization;

use App\Models\Subscription;
use App\Models\User;

/**
 * Premium status. Derived from the subscriptions table on every check (no cached flag on the user),
 * so expiry takes effect the moment current_period_end passes — no scheduler needed.
 */
class Membership
{
    public function isPremium(User|string|null $who): bool
    {
        return $this->current($who) !== null;
    }

    public function current(User|string|null $who): ?Subscription
    {
        $hash = $who instanceof User ? $who->identity_hash : $who;
        if ($hash === null || $hash === '') {
            return null;
        }

        // An auto-renewing Stars subscription keeps access for a short grace period after its period
        // end, because Telegram sends no "renewal failed" event — only the renewal payment, if it comes.
        $grace = now()->subHours((int) config('lovmi.monetization.renewal_grace_hours', 12));

        return Subscription::query()
            ->where('identity_hash', $hash)
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->whereIn('status', ['active', 'cancelled'])->where('current_period_end', '>', now()))
                ->orWhere(fn ($q) => $q->where('status', 'active')->where('auto_renew', true)->where('source', 'stars')->where('current_period_end', '>', $grace)))
            ->orderByDesc('current_period_end')
            ->first();
    }
}
