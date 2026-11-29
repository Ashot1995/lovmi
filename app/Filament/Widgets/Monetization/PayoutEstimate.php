<?php

namespace App\Filament\Widgets\Monetization;

use App\Filament\Support\MonetizationStats;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** A clearly labelled estimate. Never presented as income: Stars are paid out in TON via Fragment at a varying rate. */
class PayoutEstimate extends MonetizationWidget
{
    protected ?string $heading = 'ESTIMATE — developer-side value (not income)';

    protected ?string $description = 'Net Stars × 0.013 USD: Telegram\'s published rate on 2026-11-29. The actual payout is made in TON via Fragment, varies, and is not guaranteed.';

    protected int|array|null $columns = 1;

    protected function getStats(): array
    {
        if (! static::canView()) {
            return [];
        }
        $s = $this->stats();

        return [
            Stat::make('ESTIMATE: approx. USD value of net Stars', '≈ $'.number_format($s['estimate_usd'], 2).' (estimate)')
                ->description(static::n($s['net']).' net Stars × '.MonetizationStats::USD_PER_STAR_ESTIMATE.' USD — not income, not guaranteed')
                ->color('gray'),
        ];
    }
}
