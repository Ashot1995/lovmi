<?php

namespace App\Monetization;

use App\Models\Boost;
use App\Models\User;
use App\Services\Settings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class BoostService
{
    public function __construct(private readonly Balances $balances, private readonly FinancialAudit $audit) {}

    public function active(User $user): ?Boost
    {
        return Boost::query()->where('user_id', $user->id)->whereNull('cancelled_at')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->orderByDesc('ends_at')->first();
    }

    /** Starts a boost, or extends the running one. Runs inside the caller's transaction when there is one. */
    public function activate(User $user, int $minutes, string $source, ?int $paymentId = null): Boost
    {
        return DB::transaction(function () use ($user, $minutes, $source, $paymentId) {
            $this->lock($user);
            // After everything already running or queued, so paid boost time never overlaps.
            $queuedEnd = Boost::query()->where('user_id', $user->id)->whereNull('cancelled_at')->where('ends_at', '>', now())->max('ends_at');
            $start = $queuedEnd ? \Illuminate\Support\Carbon::parse($queuedEnd) : now();
            $boost = Boost::query()->create([
                'user_id' => $user->id, 'source' => $source, 'payment_id' => $paymentId, 'minutes' => $minutes,
                'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($minutes),
            ]);
            $this->audit->log('boost.activate', $boost, ['minutes' => $minutes, 'source' => $source, 'payment_id' => $paymentId]);

            return $boost;
        });
    }

    /** Uses one boost credit (Premium's monthly credit or a granted one). */
    public function useCredit(User $user): ?Boost
    {
        return DB::transaction(function () use ($user) {
            // Boost lock before the balance lock, the same order as every other boost path.
            $this->lock($user);
            if (! $this->balances->debit($user->identity_hash, 'boost_credits', 1, 'boost_used')) {
                return null;
            }

            return $this->activate($user, app(Settings::class)->int('boost.credit_minutes'), 'credit');
        });
    }

    /**
     * Per-member boost lock. An advisory lock instead of users FOR UPDATE: a row lock on users conflicts
     * with the FK KEY SHARE locks that payment and like inserts take, which could deadlock.
     */
    private function lock(User $user): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['lovmi:boost:'.$user->id]);
    }

    /** Remaining boosted time including queued boosts, in minutes. */
    public function remainingMinutes(User $user): int
    {
        $end = Boost::query()->where('user_id', $user->id)->whereNull('cancelled_at')->where('ends_at', '>', now())->max('ends_at');

        return $end ? (int) ceil(now()->diffInSeconds(Carbon::parse($end)) / 60) : 0;
    }

    public function cancelForPayment(int $paymentId): int
    {
        return Boost::query()->where('payment_id', $paymentId)->whereNull('cancelled_at')->where('ends_at', '>', now())
            ->update(['cancelled_at' => now(), 'ends_at' => now()]);
    }
}
