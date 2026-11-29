<?php

namespace Tests\Feature\Admin;

use App\Enums\UserStatus;
use App\Filament\Pages\Monetization\FeatureSwitches;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Monetization\AdCampaigns\AdCampaignSaver;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\CreateAdCampaign;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\EditAdCampaign;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\ViewAdCampaign;
use App\Filament\Resources\Monetization\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\Monetization\Payments\Pages\ViewPayment;
use App\Filament\Resources\Monetization\Subscriptions\Pages\ViewSubscription;
use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Models\FinancialAuditLog;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Monetization\AdService;
use App\Monetization\Features;
use App\Monetization\SubscriptionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Regression tests for the admin findings of review pass 1 (monetisation). */
class ReviewPass1AdminTest extends MonetizationTestCase
{
    public function test_old_ad_buttons_never_open_a_campaign_that_is_not_live(): void
    {
        $member = $this->member();
        $campaign = $this->campaign(['status' => 'approved']);
        AdImpression::query()->create(['public_id' => 'impold1', 'campaign_id' => $campaign->id, 'user_id' => $member->id, 'day' => now()->toDateString(), 'created_at' => now()]);

        $this->assertSame('https://example.com/offer', app(AdService::class)->click($member, 'impold1'));
        foreach (['pending', 'paused', 'rejected', 'ended'] as $status) {
            $campaign->update(['status' => $status, 'url' => 'https://changed.example/unreviewed']);
            $this->assertNull(app(AdService::class)->click($member, 'impold1'), $status);
        }
        $campaign->update(['status' => 'approved', 'ends_at' => now()->subMinute()]);
        $this->assertNull(app(AdService::class)->click($member, 'impold1'));
    }

    public function test_changing_the_advertiser_sends_the_campaign_back_to_review(): void
    {
        $this->signIn('super_admin');
        $campaign = $this->campaign(['status' => 'approved', 'advertiser' => 'Cafe']);

        Livewire::test(EditAdCampaign::class, ['record' => $campaign->id])
            ->fillForm(['advertiser' => 'Telegram Support'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('pending', $campaign->fresh()->status);
    }

    public function test_approval_applies_only_to_the_version_shown_and_never_to_the_editor(): void
    {
        $author = $this->admin('super_admin');
        $campaign = $this->campaign(['status' => 'pending', 'created_by_id' => $author->id, 'content_version' => 1]);
        $reviewer = $this->signIn('moderator');
        $this->assertTrue($reviewer->hasPermission('ads.review'));

        // The reviewer opens the approval; meanwhile the content changes (new version).
        $page = Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->mountAction('approve');
        $campaign->update(['content_version' => 2, 'url' => 'https://changed.example/']);
        $page->callMountedAction();
        $this->assertSame('pending', $campaign->fresh()->status);

        // An administrator who edited the content may not approve it.
        $campaign->update(['content_edited_by_id' => $reviewer->id]);
        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->assertActionHidden('approve');

        $campaign->update(['content_edited_by_id' => $author->id]);
        Livewire::test(ViewAdCampaign::class, ['record' => $campaign->id])->callAction('approve');
        $this->assertSame('approved', $campaign->fresh()->status);
    }

    public function test_tampered_image_path_is_refused(): void
    {
        $this->signIn('super_admin');
        Livewire::test(CreateAdCampaign::class)
            ->set('data.name', 'X')->set('data.kind', 'image')->set('data.text', 'Hello')->set('data.max_per_user_per_day', 1)
            ->set('data.image_path', ['a1b2' => '../.env'])
            ->call('create')->assertHasErrors();
        $this->assertSame(0, AdCampaign::query()->count());
        $this->assertFalse(AdCampaignSaver::validImagePath('ads/../../.env'));
        $this->assertFalse(AdCampaignSaver::validImagePath('secrets/key.png'));
    }

    public function test_master_switch_applies_what_was_confirmed_not_the_negation(): void
    {
        $this->signIn('super_admin');
        $features = app(Features::class);
        $this->assertFalse($features->isOn('emergency_stop'));

        // Admin A opens "Activate emergency stop"; admin B activates it meanwhile; A confirms.
        $page = Livewire::test(FeatureSwitches::class)->mountAction('toggleEmergencyStop');
        $features->set('emergency_stop', 'enabled', null);
        $page->callMountedAction();

        $this->assertTrue(app(Features::class)->isOn('emergency_stop'));
    }

    public function test_enter_key_submit_does_not_save_without_confirmation(): void
    {
        $this->signIn('super_admin');
        $before = app(Features::class)->mode('premium');
        Livewire::test(FeatureSwitches::class)->set('data.premium', $before === 'enabled' ? 'disabled' : 'enabled')->call('submitViaButton');

        $this->assertSame($before, app(Features::class)->mode('premium'));
    }

    public function test_refunding_an_older_renewal_keeps_the_period_paid_by_the_later_one(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        $first = $this->payment($member, 'premium_monthly', ['is_recurring' => true, 'is_first_recurring' => true]);
        $later = Payment::query()->create([
            'public_id' => 'pay'.Str::lower(Str::random(16)), 'order_id' => $first->order_id, 'user_id' => $member->id,
            'identity_hash' => $member->identity_hash, 'telegram_user_id' => $member->telegram_id, 'product_id' => $first->product_id,
            'kind' => 'subscription', 'quantity' => 1, 'currency' => 'XTR', 'stars' => $first->stars,
            'telegram_payment_charge_id' => 'charge-'.Str::random(20), 'status' => 'paid', 'paid_at' => now(), 'is_recurring' => true,
        ]);
        $end = now()->addDays(50)->startOfSecond();
        $subscription = $this->subscription($member, ['source' => 'stars', 'auto_renew' => true, 'telegram_payment_charge_id' => $first->telegram_payment_charge_id, 'current_period_end' => $end]);

        Livewire::test(ViewPayment::class, ['record' => $first->id])->callAction('refund', ['reason' => 'Complaint about month 1']);

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->auto_renew);
        $this->assertEquals($end->copy()->subDays(30)->getTimestamp(), $subscription->current_period_end->getTimestamp());
        $this->assertSame([], $this->telegramCalls('editUserStarSubscription'));
        $this->assertSame('paid', $later->fresh()->status);
    }

    public function test_paid_subscription_cannot_be_extended_and_banned_members_get_no_grant(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        $subscription = $this->subscription($member, ['source' => 'stars']);
        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])->assertActionHidden('extend');

        $banned = $this->member(['status' => UserStatus::Banned]);
        Livewire::test(ViewMember::class, ['record' => $banned->id])->assertActionHidden('grantPremium');
    }

    public function test_revoke_reason_is_not_written_to_the_financial_audit_trail(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        $subscription = $this->subscription($member);
        Livewire::test(ViewSubscription::class, ['record' => $subscription->id])->callAction('revoke', ['reason' => 'Asked by jane@example.com']);

        $log = FinancialAuditLog::query()->where('action', 'subscription.revoke')->sole();
        $this->assertStringNotContainsString('jane@example.com', json_encode($log->metadata));
        $this->assertStringContainsString('jane@example.com', (string) $subscription->fresh()->note);
    }

    public function test_unmatched_payment_can_be_refunded_once(): void
    {
        $this->signIn('super_admin');
        $event = PaymentEvent::query()->create([
            'type' => 'payment', 'event_key' => 'pay:forged-1', 'telegram_user_id' => 777001, 'invoice_payload' => 'lv1:bogus',
            'currency' => 'XTR', 'total_amount' => 100, 'telegram_payment_charge_id' => 'forged-1', 'status' => 'unmatched', 'error' => 'unknown_order',
        ]);

        Livewire::test(ListPaymentEvents::class)->callTableAction('refundUnmatched', $event, ['reason' => 'No matching order']);

        $calls = $this->telegramCalls('refundStarPayment');
        $this->assertCount(1, $calls);
        $this->assertSame('forged-1', $calls[0][1]['telegram_payment_charge_id']);
        $this->assertSame('refunded', $event->fresh()->status);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'payment.unmatched_refunded')->exists());

        // Refunded events leave the open list; a second refund is impossible.
        Livewire::test(ListPaymentEvents::class)->assertCanNotSeeTableRecords([$event]);
        Http::assertSentCount(1);
    }

    // --- review pass 2 ------------------------------------------------------------------------------

    public function test_unmatched_refund_claims_the_event_and_reverts_on_telegram_failure(): void
    {
        $this->signIn('super_admin');
        $event = PaymentEvent::query()->create([
            'type' => 'payment', 'event_key' => 'pay:forged-2', 'telegram_user_id' => 777002, 'invoice_payload' => 'lv1:bogus',
            'currency' => 'XTR', 'total_amount' => 50, 'telegram_payment_charge_id' => 'forged-2', 'status' => 'unmatched',
        ]);
        $this->telegramFails(400, 'Bad Request: CHARGE_ALREADY_REFUNDED');
        Livewire::test(ListPaymentEvents::class)->callTableAction('refundUnmatched', $event, ['reason' => 'test']);
        $this->assertSame('unmatched', $event->fresh()->status);

        // Settled meanwhile by the processor: the refund is refused, Telegram is not called.
        $this->fakeTelegram();
        $page = Livewire::test(ListPaymentEvents::class)->mountTableAction('refundUnmatched', $event);
        $event->update(['status' => 'processed']);
        $page->setTableActionData(['reason' => 'test'])->callMountedTableAction();
        $this->assertSame([], $this->telegramCalls('refundStarPayment'));
        $this->assertSame('processed', $event->fresh()->status);
    }

    public function test_bulk_save_never_overwrites_a_change_made_meanwhile(): void
    {
        $this->signIn('super_admin');
        $features = app(Features::class);
        $features->set('boost', 'disabled', null);
        $page = Livewire::test(FeatureSwitches::class);

        // Another administrator enables boosts while this page is open; this one only changes undo.
        $features->set('boost', 'purchase', null);
        $page->set('data.undo_skip', 'everyone')->call('save');

        $this->assertSame('purchase', app(Features::class)->mode('boost'));
        $this->assertSame('everyone', app(Features::class)->mode('undo_skip'));

        // A conflicting edit of the same field is refused.
        $page = Livewire::test(FeatureSwitches::class);
        $features->set('boost', 'disabled', null);
        $page->set('data.boost', 'purchase')->call('save');
        $this->assertSame('disabled', app(Features::class)->mode('boost'));
    }

    public function test_extend_is_refused_after_a_concurrent_revoke(): void
    {
        $admin = $this->signIn('super_admin');
        $subscription = $this->subscription($this->member());
        $subscription->update(['status' => 'revoked', 'current_period_end' => now()]);

        $this->expectException(HttpException::class);
        app(SubscriptionService::class)->extend($subscription, 10, $admin);
    }
}
