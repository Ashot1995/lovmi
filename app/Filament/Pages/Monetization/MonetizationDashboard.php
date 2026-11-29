<?php

namespace App\Filament\Pages\Monetization;

use App\Filament\Support\Access;
use App\Filament\Support\MonetizationStats;
use App\Filament\Widgets\Monetization\AdStats;
use App\Filament\Widgets\Monetization\PayoutEstimate;
use App\Filament\Widgets\Monetization\PremiumStats;
use App\Filament\Widgets\Monetization\RevenueStats;
use App\Filament\Widgets\Monetization\SalesStats;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** Aggregates only (monetization.view). Nothing on this page identifies a member, an identity or a Telegram charge. */
class MonetizationDashboard extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?string $navigationLabel = 'Revenue overview';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'monetization';

    protected static ?string $title = 'Monetization overview';

    public static function canAccess(): bool
    {
        return Access::can('monetization.view');
    }

    protected function getHeaderWidgets(): array
    {
        return [RevenueStats::class, PremiumStats::class, SalesStats::class, AdStats::class, PayoutEstimate::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('About these numbers')->compact()->schema([
                TextEntry::make('computed_at')->label('Computed')
                    ->state(fn (): string => app(MonetizationStats::class)->all()['computed_at'])
                    ->helperText('Cached for up to '.MonetizationStats::CACHE_SECONDS.' seconds. Amounts are Telegram Stars recorded in our database; '
                        .'the USD figure above is an estimate only and is not income.'),
            ]),
        ]);
    }
}
