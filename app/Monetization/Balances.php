<?php

namespace App\Monetization;

use App\Models\Balance;
use Illuminate\Support\Facades\DB;

/**
 * Purchased / granted balances (extra likes, super likes, boost credits), keyed by identity hash.
 * Every change locks the balance row and writes a ledger entry in the same transaction; the
 * CHECK (amount >= 0) constraint makes overspending impossible even if a caller is wrong.
 */
class Balances
{
    public const KINDS = ['extra_likes', 'super_likes', 'boost_credits'];

    public function get(?string $identityHash, string $kind): int
    {
        return $identityHash === null ? 0 : (int) Balance::query()->where('identity_hash', $identityHash)->where('kind', $kind)->value('amount');
    }

    /**
     * Adds to a balance. With an idempotency key, a repeated call (duplicate update, retried job) is a no-op.
     * Must run inside a transaction when combined with other writes; opens its own otherwise.
     */
    public function credit(string $identityHash, string $kind, int $amount, string $reason, ?int $paymentId = null, ?string $idempotencyKey = null): bool
    {
        return DB::transaction(function () use ($identityHash, $kind, $amount, $reason, $paymentId, $idempotencyKey) {
            if ($idempotencyKey !== null && DB::table('balance_ledger')->where('idempotency_key', $idempotencyKey)->exists()) {
                return false;
            }
            $row = $this->lock($identityHash, $kind);
            $row->amount += $amount;
            $row->save();
            $this->ledger($identityHash, $kind, $amount, $row->amount, $reason, $paymentId, $idempotencyKey);

            return true;
        });
    }

    /** Takes exactly $amount if available; returns false (and changes nothing) otherwise. */
    public function debit(string $identityHash, string $kind, int $amount, string $reason, ?int $paymentId = null): bool
    {
        return DB::transaction(function () use ($identityHash, $kind, $amount, $reason, $paymentId) {
            $row = $this->lock($identityHash, $kind);
            if ($row->amount < $amount) {
                return false;
            }
            $row->amount -= $amount;
            $row->save();
            $this->ledger($identityHash, $kind, -$amount, $row->amount, $reason, $paymentId);

            return true;
        });
    }

    /** Takes up to $amount (used by refunds: what was already spent cannot be taken back). Returns what was taken. */
    public function debitUpTo(string $identityHash, string $kind, int $amount, string $reason, ?int $paymentId = null): int
    {
        return DB::transaction(function () use ($identityHash, $kind, $amount, $reason, $paymentId) {
            $row = $this->lock($identityHash, $kind);
            $taken = min($amount, $row->amount);
            if ($taken > 0) {
                $row->amount -= $taken;
                $row->save();
                $this->ledger($identityHash, $kind, -$taken, $row->amount, $reason, $paymentId);
            }

            return $taken;
        });
    }

    private function lock(string $identityHash, string $kind): Balance
    {
        DB::statement(
            'INSERT INTO balances (identity_hash, kind, amount, created_at, updated_at) VALUES (?, ?, 0, now(), now())
             ON CONFLICT (identity_hash, kind) DO NOTHING',
            [$identityHash, $kind],
        );

        return Balance::query()->where('identity_hash', $identityHash)->where('kind', $kind)->lockForUpdate()->firstOrFail();
    }

    private function ledger(string $identityHash, string $kind, int $delta, int $after, string $reason, ?int $paymentId, ?string $key = null): void
    {
        DB::table('balance_ledger')->insert([
            'identity_hash' => $identityHash, 'kind' => $kind, 'delta' => $delta, 'balance_after' => $after,
            'reason' => $reason, 'payment_id' => $paymentId, 'idempotency_key' => $key, 'created_at' => now(),
        ]);
    }
}
