<?php

namespace App\Filament\Widgets\Monetization;

use Filament\Widgets\StatsOverviewWidget\Stat;

class SalesStats extends MonetizationWidget
{
    protected ?string $heading = 'Sales by product kind';

    protected ?string $description = 'All time. Count of payments and gross Stars; refunded Stars shown separately.';

    private const LABELS = [
        'subscription' => 'Premium subscription',
        'boost' => 'Boost',
        'super_likes' => 'Super Likes',
        'extra_likes' => 'Additional likes',
    ];

    protected function getStats(): array
    {
        if (! static::canView()) {
            return [];
        }
        $stats = [];
        foreach ($this->stats()['sales'] as $kind => $row) {
            $stats[] = Stat::make(self::LABELS[$kind] ?? $kind, static::n($row['count']).' sales')
                ->description(static::stars($row['stars']).' gross · '.static::n($row['refunded']).' refunded');
        }

        return $stats;
    }
}
