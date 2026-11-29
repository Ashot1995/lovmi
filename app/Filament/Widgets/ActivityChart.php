<?php

namespace App\Filament\Widgets;

use App\Filament\Support\Access;
use App\Filament\Support\DashboardStats;
use Filament\Widgets\ChartWidget;

class ActivityChart extends ChartWidget
{
    protected ?string $heading = 'New accounts and likes, last 14 days';

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '280px';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return Access::can('dashboard.view');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        if (! static::canView()) {
            return ['datasets' => [], 'labels' => []];
        }

        $series = app(DashboardStats::class)->series(14);

        return [
            'labels' => $series['labels'],
            'datasets' => [
                ['label' => 'New accounts', 'data' => $series['registrations'], 'borderColor' => '#e11d48', 'backgroundColor' => '#e11d48'],
                ['label' => 'Likes', 'data' => $series['likes'], 'borderColor' => '#2563eb', 'backgroundColor' => '#2563eb'],
            ],
        ];
    }
}
