<?php

namespace App\Filament\Widgets\Monetization;

use Filament\Widgets\StatsOverviewWidget\Stat;

class AdStats extends MonetizationWidget
{
    protected ?string $heading = 'Sponsored placements';

    protected ?string $description = 'Aggregate counts over all campaigns. Active = approved and inside its date window.';

    protected function getStats(): array
    {
        if (! static::canView()) {
            return [];
        }
        $s = $this->stats();

        return [
            Stat::make('Active campaigns', static::n($s['ads_active']))->description(static::n($s['ads_pending']).' waiting for review'),
            Stat::make('Impressions', static::n($s['ads_impressions'])),
            Stat::make('Clicks', static::n($s['ads_clicks'])),
            Stat::make('Click-through rate', static::n($s['ads_ctr'], 2).'%')->description('Clicks ÷ impressions'),
        ];
    }
}
