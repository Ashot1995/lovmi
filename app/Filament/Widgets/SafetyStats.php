<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Access;
use App\Filament\Support\DashboardStats;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SafetyStats extends StatsOverviewWidget
{
    protected ?string $heading = 'Safety';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return Access::can('dashboard.view');
    }

    protected function getStats(): array
    {
        if (! static::canView()) {
            return [];
        }

        $s = app(DashboardStats::class)->all();
        $n = fn (int|float $value): string => number_format($value, is_float($value) ? 1 : 0);

        return [
            Stat::make('Open reports', $n($s['reports_open']))->color($s['reports_open'] > 0 ? 'warning' : 'success'),
            Stat::make('Blocks', $n($s['blocks_total']))->description('Total blocks between people'),
            Stat::make('Suspended accounts', $n($s['users_suspended'])),
            Stat::make('Banned accounts', $n($s['users_banned'])),
        ];
    }
}
