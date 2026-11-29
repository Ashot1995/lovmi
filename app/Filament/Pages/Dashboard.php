<?php

namespace App\Filament\Pages;

use App\Filament\Support\Access;
use App\Filament\Widgets\ActivityChart;
use App\Filament\Widgets\AudienceStats;
use App\Filament\Widgets\EngagementStats;
use App\Filament\Widgets\SafetyStats;
use Filament\Pages\Dashboard as BaseDashboard;

/** Aggregate numbers only. Nothing on this page identifies a member. */
class Dashboard extends BaseDashboard
{
    public static function canAccess(): bool
    {
        return Access::can('dashboard.view');
    }

    public function getWidgets(): array
    {
        return [
            AudienceStats::class,
            EngagementStats::class,
            SafetyStats::class,
            ActivityChart::class,
        ];
    }
}
