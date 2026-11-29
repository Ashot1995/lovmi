<?php

namespace Tests\Feature\Bot;

use App\Enums\NotificationType;
use App\Models\AdminUser;
use App\Models\FinancialAuditLog;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\ModerationService;
use App\Services\NotificationService;

/** Regression tests for the full-project audit, pass 5. */
class AuditPass5Test extends MonetizationTestCase
{
    public function test_a_ban_turns_off_premium_renewal_at_telegram(): void
    {
        $this->openShop();
        $member = User::factory()->member()->create();
        $this->pay($member, $this->order($member, 'premium_monthly'));

        app(ModerationService::class)->ban($member, AdminUser::factory()->create(), 'Scam');

        $this->assertCount(1, $this->telegramCalls('editUserStarSubscription'));
        $this->assertFalse(Subscription::query()->sole()->auto_renew);
    }

    public function test_failed_renewal_stops_of_banned_members_are_retried(): void
    {
        $member = User::factory()->member()->create(['status' => 'banned']);
        Subscription::query()->create(['user_id' => $member->id, 'identity_hash' => $member->identity_hash, 'source' => 'stars', 'status' => 'active',
            'auto_renew' => true, 'telegram_payment_charge_id' => 'charge-banned', 'started_at' => now(), 'current_period_end' => now()->addDays(10)]);

        $this->assertSame(1, app(AccountDeletionService::class)->retryStoppingRenewals());
    }

    // --- pass 6 ---------------------------------------------------------------------------------------

    public function test_banned_member_gets_no_renew_in_premium_nudge(): void
    {
        $member = User::factory()->member()->create(['status' => 'banned']);
        app(NotificationService::class)->notify($member, NotificationType::Premium, 'premium-expired:test', ['kind' => 'expired']);

        $this->assertNotSent('/premium', $member);
    }

    public function test_retried_renewal_stop_of_a_banned_identity_is_audited_as_banned(): void
    {
        $member = User::factory()->member()->create(['status' => 'banned']);
        Subscription::query()->create(['user_id' => $member->id, 'identity_hash' => $member->identity_hash, 'source' => 'stars', 'status' => 'active',
            'auto_renew' => true, 'telegram_payment_charge_id' => 'charge-b2', 'started_at' => now(), 'current_period_end' => now()->addDays(10)]);
        app(AccountDeletionService::class)->retryStoppingRenewals();

        $this->assertTrue(FinancialAuditLog::query()->where('action', 'subscription.cancel')->where('metadata->by', 'banned')->exists());
    }
}
