<?php

namespace Tests\Feature\Admin;

use App\Filament\Support\MonetizationStats;
use App\Filament\Widgets\Monetization\PayoutEstimate;
use App\Filament\Widgets\Monetization\RevenueStats;
use App\Models\Refund;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

class MonetizationDashboardTest extends MonetizationTestCase
{
    private function seedFinancials(): array
    {
        Carbon::setTestNow('2026-11-29 12:00:00');
        $a = $this->member([], ['display_name' => 'Paying Person']);
        $b = $this->member();
        $c = $this->member();
        $d = $this->member();
        $e = $this->member();
        $f = $this->member();

        // A: Stars subscription, first charge 40 days ago and one renewal 10 days ago.
        $first = $this->payment($a, 'premium_monthly', ['is_recurring' => true, 'is_first_recurring' => true, 'paid_at' => now()->subDays(40)]);
        $this->payment($a, 'premium_monthly', ['is_recurring' => true, 'is_first_recurring' => false, 'paid_at' => now()->subDays(10), 'order_id' => $first->order_id]);
        $this->subscription($a, ['source' => 'stars', 'auto_renew' => true, 'telegram_payment_charge_id' => $first->telegram_payment_charge_id, 'current_period_end' => now()->addDays(20)]);
        // B: additional likes bought today and refunded today.
        $refunded = $this->payment($b, 'extra_likes_10', ['status' => 'refunded', 'refunded_stars' => 15, 'refunded_at' => now()]);
        Refund::query()->create(['payment_id' => $refunded->id, 'stars' => 15, 'source' => 'admin', 'adjustments' => [], 'created_at' => now()]);
        // C: a boost today.
        $this->payment($c, 'boost_30m');
        // D complimentary, E expired, F renewal cancelled but still inside the period.
        $this->subscription($d);
        $this->subscription($e, ['source' => 'stars', 'status' => 'expired', 'current_period_end' => now()->subDays(3)]);
        $this->subscription($f, ['source' => 'stars', 'status' => 'cancelled', 'current_period_end' => now()->addDays(4)]);

        $this->campaign(['status' => 'approved', 'impressions_count' => 1000, 'clicks_count' => 25]);
        $this->campaign(['status' => 'pending']);

        return [$a, $first];
    }

    public function test_numbers_come_from_the_database(): void
    {
        $this->seedFinancials();
        $s = app(MonetizationStats::class)->all();

        $this->assertSame(240, $s['gross']);
        $this->assertSame(40, $s['gross_today']);
        $this->assertSame(140, $s['gross_month']);
        $this->assertSame(15, $s['refunded']);
        $this->assertSame(225, $s['net']);
        $this->assertSame(25, $s['net_today']);
        $this->assertSame(4, $s['payments_count']);
        $this->assertSame(3, $s['premium_members']);
        $this->assertSame(1, $s['premium_complimentary']);
        $this->assertSame(1, $s['premium_cancelled']);
        $this->assertSame(1, $s['premium_expired']);
        $this->assertSame(2, $s['paying_users']);
        $this->assertSame(1, $s['paying_subscribers']);
        $this->assertSame(6, $s['registered_members']);
        $this->assertSame(16.7, $s['conversion_rate']);
        $this->assertSame(1, $s['renewals']);
        $this->assertSame(1, $s['ended_periods']);
        $this->assertSame(100.0, $s['renewal_rate']);
        $this->assertSame(['count' => 2, 'stars' => 200, 'refunded' => 0], $s['sales']['subscription']);
        $this->assertSame(['count' => 1, 'stars' => 15, 'refunded' => 15], $s['sales']['extra_likes']);
        $this->assertSame(['count' => 1, 'stars' => 25, 'refunded' => 0], $s['sales']['boost']);
        $this->assertSame(['count' => 0, 'stars' => 0, 'refunded' => 0], $s['sales']['super_likes']);
        $this->assertSame(1, $s['ads_active']);
        $this->assertSame(1000, $s['ads_impressions']);
        $this->assertSame(25, $s['ads_clicks']);
        $this->assertSame(2.5, $s['ads_ctr']);
        $this->assertEqualsWithDelta(225 * 0.013, $s['estimate_usd'], 0.006);
    }

    public function test_analyst_sees_aggregates_only_and_no_payments(): void
    {
        [$member, $payment] = $this->seedFinancials();
        $this->signIn('analyst');

        $this->get('/admin/monetization')->assertOk()
            ->assertSee('Gross Stars, all time')->assertSee('240')
            ->assertSee('ESTIMATE')->assertSee('not income')->assertSee('Fragment')
            ->assertSee('Renewal rate')
            ->assertDontSee('Paying Person')->assertDontSee($member->public_id)
            ->assertDontSee($payment->public_id)->assertDontSee($payment->telegram_payment_charge_id);

        Livewire::test(RevenueStats::class)->assertSee('225');
        Livewire::test(PayoutEstimate::class)->assertSee('(estimate)');

        $this->get('/admin/payments')->assertForbidden();
        $this->get('/admin/payments/'.$payment->id)->assertForbidden();
        $this->get('/admin/subscriptions')->assertForbidden();
        $this->get('/admin/members/'.$member->id)->assertForbidden();
    }

    public function test_support_and_moderator_cannot_see_revenue(): void
    {
        foreach (['support', 'moderator'] as $role) {
            $this->assertFalse($this->admin($role)->hasPermission('monetization.view'), $role);
        }
        $this->signIn('support');
        $this->get('/admin/monetization')->assertForbidden();
        $this->assertFalse(RevenueStats::canView());
    }
}
