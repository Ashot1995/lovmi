<?php

namespace App\Filament\Widgets\Monetization;

use Filament\Widgets\StatsOverviewWidget\Stat;

class RevenueStats extends MonetizationWidget
{
    protected ?string $heading = 'Telegram Stars received';

    protected ?string $description = 'Sums of recorded payments, in Stars. Periods are UTC: today from 00:00 UTC, this month from the 1st 00:00 UTC. Gross includes payments refunded later; refunds count on the day they were recorded.';

    protected function getStats(): array
    {
        if (! static::canView()) {
            return [];
        }
        $s = $this->stats();

        return [
            Stat::make('Gross Stars, all time', static::stars($s['gross']))->description(static::n($s['payments_count']).' payments'),
            Stat::make('Refunded Stars, all time', static::stars($s['refunded']))->description(static::n($s['refunds_count']).' refunds')->color('danger'),
            Stat::make('Net Stars, all time', static::stars($s['net']))->description('Gross minus refunded')->color('success'),
            Stat::make('Gross Stars today (UTC)', static::stars($s['gross_today']))->description(static::n($s['payments_today']).' payments · net '.static::n($s['net_today'])),
            Stat::make('Gross Stars this month (UTC)', static::stars($s['gross_month']))->description(static::n($s['payments_month']).' payments · net '.static::n($s['net_month'])),
            Stat::make('Refunded this month (UTC)', static::stars($s['refunded_month']))->description('Today: '.static::n($s['refunded_today'])),
        ];
    }
}
