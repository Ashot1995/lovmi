<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Monetization\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Monetization\Subscriptions\Pages\ViewSubscription;
use App\Models\FinancialAuditLog;
use App\Models\Subscription;
use App\Monetization\Balances;
use App\Monetization\Membership;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

class MonetizationSubscriptionsTest extends MonetizationTestCase
{
    public function test_grant_complimentary_premium_from_the_member_page(): void
    {
        $admin = $this->signIn('super_admin');
        $member = $this->member();

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('grantPremium', ['days' => 0])->assertHasFormErrors(['days']);
        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('grantPremium', ['days' => 366])->assertHasFormErrors(['days']);
        $this->assertDatabaseCount('subscriptions', 0);

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('grantPremium', ['days' => 14, 'note' => 'Contest winner'])->assertHasNoFormErrors();

        $subscription = Subscription::query()->sole();
        $this->assertSame('complimentary', $subscription->source);
        $this->assertSame($admin->id, $subscription->granted_by_id);
        $this->assertSame('Contest winner', $subscription->note);
        $this->assertEqualsWithDelta(now()->addDays(14)->timestamp, $subscription->current_period_end->timestamp, 5);
        $this->assertTrue(app(Membership::class)->isPremium($member->fresh()));
        $this->assertAudited('subscription.grant', $admin->id, $subscription->id);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'subscription.grant')->where('admin_user_id', $admin->id)->exists());
    }

    public function test_member_page_shows_premium_and_balances_to_users_view(): void
    {
        $member = $this->member();
        $this->subscription($member, ['current_period_end' => now()->addDays(5)->setTime(12, 0)]);
        app(Balances::class)->credit($member->identity_hash, 'super_likes', 7, 'test');
        $this->signIn('support');

        $this->get('/admin/members/'.$member->id)->assertOk()
            ->assertSee('Premium')->assertSee('Yes (complimentary)')->assertSee(now()->addDays(5)->format('Y-m-d').' 12:00 UTC')
            ->assertSee('Super Likes');

        // Support has users.view but not subscriptions.manage.
        Livewire::test(ViewMember::class, ['record' => $member->id])->assertActionHidden('grantPremium');
        $this->assertSame(1, Subscription::query()->count());
    }

    public function test_extend_and_revoke_complimentary_premium(): void
    {
        $admin = $this->signIn('super_admin');
        $member = $this->member();
        $subscription = $this->subscription($member);
        $end = $subscription->current_period_end;

        Livewire::test(ListSubscriptions::class)
            ->assertCanSeeTableRecords([$subscription])
            ->callAction(TestAction::make('extend')->table($subscription), ['days' => 400])->assertHasFormErrors(['days']);
        Livewire::test(ListSubscriptions::class)
            ->callAction(TestAction::make('extend')->table($subscription), ['days' => 10])->assertHasNoFormErrors();
        $this->assertEqualsWithDelta($end->copy()->addDays(10)->timestamp, $subscription->fresh()->current_period_end->timestamp, 2);
        $this->assertAudited('subscription.extend', $admin->id, $subscription->id);

        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])
            ->callAction('revoke', ['reason' => ''])->assertHasFormErrors(['reason']);
        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])
            ->callAction('revoke', ['reason' => 'Granted by mistake'])->assertHasNoFormErrors();
        $this->assertSame('revoked', $subscription->fresh()->status);
        $this->assertFalse(app(Membership::class)->isPremium($member->fresh()));
        $this->assertAudited('subscription.revoke', $admin->id, $subscription->id);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'subscription.revoke')->exists());
    }

    public function test_paid_stars_subscription_cannot_be_revoked(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        $payment = $this->payment($member, 'premium_monthly', ['is_recurring' => true, 'is_first_recurring' => true]);
        $subscription = $this->subscription($member, ['source' => 'stars', 'auto_renew' => true, 'telegram_payment_charge_id' => $payment->telegram_payment_charge_id]);

        $page = Livewire::test(ViewSubscription::class, ['record' => $subscription->id])
            ->assertActionHidden('revoke')
            // Free days on a Stars subscription would be absorbed by the next paid renewal.
            ->assertActionHidden('extend');
        try {
            $page->callAction('revoke', ['reason' => 'Bypass']);
        } catch (\Throwable) {
            // Refusing loudly is fine.
        }
        $this->assertSame('active', $subscription->fresh()->status);

        // The view page lists the payment that opened the subscription.
        $this->get('/admin/subscriptions/'.$subscription->id)->assertOk()->assertSee($payment->public_id);
    }

    public function test_search_by_member_public_id(): void
    {
        $this->signIn('super_admin');
        $first = $this->subscription($a = $this->member());
        $second = $this->subscription($this->member());

        Livewire::test(ListSubscriptions::class)->searchTable($a->public_id)
            ->assertCanSeeTableRecords([$first])->assertCanNotSeeTableRecords([$second]);
    }
}
