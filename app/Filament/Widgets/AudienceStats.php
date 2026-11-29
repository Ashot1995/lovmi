<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Access;
use App\Filament\Support\DashboardStats;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AudienceStats extends StatsOverviewWidget
{
    protected ?string $heading = 'Audience';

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
            Stat::make('Registered users', $n($s['users_registered']))->description($n($s['users_total']).' accounts started (incl. unfinished registrations)'),
            Stat::make('Completed profiles', $n($s['profiles_completed'])),
            Stat::make('Active profiles', $n($s['profiles_active']))->description('Active account with a complete profile'),
            Stat::make('DAU / WAU / MAU', $n($s['dau']).' / '.$n($s['wau']).' / '.$n($s['mau']))->description('Registered members active in the last 1 / 7 / 30 days'),
            Stat::make('New accounts today (UTC)', $n($s['new_today']))->description($n($s['new_week']).' in the last 7 days'),
            Stat::make('Registration completion', $n($s['registration_rate']).'%')->description($n($s['users_registered']).' of '.$n($s['users_total']).' finished registration'),
        ];
    }
}
