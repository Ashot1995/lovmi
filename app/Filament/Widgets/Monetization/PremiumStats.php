<?php

namespace App\Filament\Widgets\Monetization;

use Filament\Widgets\StatsOverviewWidget\Stat;

class PremiumStats extends MonetizationWidget
{
    protected ?string $heading = 'Premium';

    protected ?string $description = 'Current Premium = subscription with status active or cancelled whose current period ends in the future.';

    protected function getStats(): array
    {
        if (! static::canView()) {
            return [];
        }
        $s = $this->stats();

        return [
            Stat::make('Members with current Premium', static::n($s['premium_members']))
                ->description(static::n($s['premium_paid']).' paid (Stars) · '.static::n($s['premium_complimentary']).' complimentary'),
            Stat::make('Complimentary Premium, current', static::n($s['premium_complimentary'])),
            Stat::make('Renewal cancelled', static::n($s['premium_cancelled']))
                ->description('Status cancelled; '.static::n($s['premium_cancelled_in_period']).' still inside their paid period'),
            Stat::make('Expired subscriptions', static::n($s['premium_expired'])),
            Stat::make('Paying members', static::n($s['paying_users']))
                ->description('Distinct identities with at least one payment not refunded'),
            Stat::make('Free → Premium conversion', static::n($s['conversion_rate'], 1).'%')
                ->description(static::n($s['paying_subscribers']).' paying subscribers ÷ '.static::n($s['registered_members']).' registered members (all time)'),
            Stat::make('Renewal rate', static::n($s['renewal_rate'], 1).'%')
                ->description(static::n($s['renewals']).' renewal charges (recurring, not first) ÷ '.static::n($s['ended_periods'])
                    .' paid periods that have ended (subscription charges paid ≥ '.$s['period_days'].' days ago), all time'),
        ];
    }
}
