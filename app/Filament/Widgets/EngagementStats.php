<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Access;
use App\Filament\Support\DashboardStats;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class EngagementStats extends StatsOverviewWidget
{
    protected ?string $heading = 'Engagement';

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
            Stat::make('Likes today', $n($s['likes_today']))->description($n($s['likes_total']).' in total'),
            Stat::make('Mutual matches today', $n($s['matches_today']))->description($n($s['matches_total']).' in total'),
            Stat::make('Match conversion', $n($s['match_rate']).'%')->description('Matches per like'),
            Stat::make('Daily like limit', $n($s['like_limit']))->description('Likes per person per day'),
            Stat::make('Like allowance used today', $n($s['like_users_today']))->description('People who liked; average '.$n($s['like_average_today']).' likes each'),
            Stat::make('Reached the daily limit', $n($s['like_exhausted_today']))->description('People who used their whole allowance today'),
            Stat::make('Referral conversions', $n($s['referrals_converted']))->description($n($s['referral_rate']).'% of '.$n($s['referrals_total']).' referrals completed a profile'),
        ];
    }
}
