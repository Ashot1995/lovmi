<?php

namespace App\Filament\Widgets\Monetization;

use App\Filament\Support\Access;
use App\Filament\Support\MonetizationStats;
use Filament\Widgets\StatsOverviewWidget;

/** Aggregate-only monetisation widgets (monetization.view). Rendered with the page so numbers are visible immediately. */
abstract class MonetizationWidget extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return Access::can('monetization.view');
    }

    /** @return array<string, mixed> */
    protected function stats(): array
    {
        return app(MonetizationStats::class)->all();
    }

    protected static function n(int|float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals);
    }

    protected static function stars(int $value): string
    {
        return number_format($value).' ⭐';
    }
}
