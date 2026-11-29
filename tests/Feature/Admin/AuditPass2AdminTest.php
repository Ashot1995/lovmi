<?php

namespace Tests\Feature\Admin;

use App\Enums\UserStatus;
use App\Filament\Pages\Monetization\FeatureSwitches;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Monetization\Subscriptions\Pages\ViewSubscription;
use App\Filament\Support\MonetizationStats;
use App\Models\Subscription;
use App\Monetization\Features;
use App\Monetization\SubscriptionService;
use App\Services\AccountDeletionService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Regression tests for the full-project audit, pass 2 (admin panel). */
class AuditPass2AdminTest extends MonetizationTestCase
{
    public function test_delete_member_while_the_bot_lock_is_held_is_refused_cleanly(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        // The member's own update holds the bot lock longer than the action waits.
        Cache::shouldReceive('lock')->andReturn(new class
        {
            public function block($seconds, $callback = null)
            {
                throw new LockTimeoutException;
            }
        });
        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('deleteMember', ['reason' => 'test', 'notify' => false, 'confirm' => 'DELETE'])
            ->assertNoRedirect();

        $this->assertNotSame(UserStatus::Deleted, $member->fresh()->status);
    }

    public function test_extend_is_refused_for_a_banned_or_deleted_member(): void
    {
        $admin = $this->signIn('super_admin');
        $member = $this->member(['status' => UserStatus::Banned]);
        $subscription = $this->subscription($member, ['status' => 'expired', 'current_period_end' => now()->subDay()]);

        $this->expectException(HttpException::class);
        app(SubscriptionService::class)->extend($subscription, 10, $admin);
    }

    public function test_deleted_accounts_leave_the_premium_statistics(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        $this->subscription($member, ['current_period_end' => now()->addDays(300)]);
        $this->assertSame(1, app(MonetizationStats::class)->all()['premium_complimentary']);

        app(AccountDeletionService::class)->delete($member);
        MonetizationStats::forget();

        $this->assertSame('revoked', Subscription::query()->sole()->status);
        $this->assertSame(0, app(MonetizationStats::class)->all()['premium_members']);
    }

    public function test_extend_is_hidden_for_a_suspended_member(): void
    {
        $this->signIn('super_admin');
        $member = $this->member(['status' => UserStatus::Suspended, 'suspended_until' => now()->addDay()]);
        $subscription = $this->subscription($member);

        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])
            ->assertActionHidden('extend');
    }

    public function test_payments_cannot_be_enabled_without_a_support_contact(): void
    {
        $this->signIn('super_admin');
        config(['lovmi.monetization.support_contact' => null]);
        Livewire::test(FeatureSwitches::class)->callAction('togglePayments');

        $this->assertFalse(app(Features::class)->isOn('payments'));
    }
}
