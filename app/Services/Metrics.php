<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Aggregate daily counters. No user identifiers are ever recorded here. */
class Metrics
{
    public function increment(string $metric, int $by = 1): void
    {
        try {
            DB::statement(
                'INSERT INTO metric_counters (day, metric, value) VALUES (?, ?, ?)
                 ON CONFLICT (day, metric) DO UPDATE SET value = metric_counters.value + EXCLUDED.value',
                [now()->toDateString(), $metric, $by],
            );
        } catch (Throwable) {
            // Analytics must never break a user-facing operation.
        }
    }

    public function total(string $metric, ?string $fromDay = null): int
    {
        return (int) DB::table('metric_counters')->where('metric', $metric)
            ->when($fromDay, fn ($query) => $query->where('day', '>=', $fromDay))->sum('value');
    }
}
