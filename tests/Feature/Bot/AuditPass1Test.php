<?php

namespace Tests\Feature\Bot;

use App\Enums\ModerationStatus;
use App\Enums\ReportCategory;
use App\Logging\RedactSecrets;
use App\Models\FinancialAuditLog;
use App\Models\PaymentEvent;
use App\Models\Profile;
use App\Models\ProfileSkip;
use App\Models\Report;
use App\Models\User;
use App\Monetization\AdService;
use App\Monetization\Balances;
use App\Monetization\Features;
use App\Monetization\PaymentProcessor;
use App\Services\AccountDeletionService;
use App\Services\DailyLikeAllowance;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\ProfileService;
use App\Services\ReportService;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Regression tests for the full-project audit, pass 1. */
class AuditPass1Test extends MonetizationTestCase
{
    public function test_purchased_super_likes_stay_usable_when_the_switch_changes(): void
    {
        $member = User::factory()->member(['gender' => 'man'])->create();
        $target = User::factory()->member()->create();
        app(Balances::class)->credit($member->identity_hash, 'super_likes', 2, 'purchase', null, 'test-super');
        app(Features::class)->set('super_like', 'disabled', null);

        $result = app(LikeService::class)->superLike($member, $target);

        $this->assertTrue($result->created());
        $this->assertSame(1, app(Balances::class)->get($member->identity_hash, 'super_likes'));
    }

    public function test_unmatched_payment_whose_refund_arrived_first_is_settled(): void
    {
        $member = User::factory()->member()->create();
        // Refund first (no payment yet), then a payment that matches no order.
        $this->sendUpdate(['update_id' => $this->nextUpdateId(), 'message' => [
            'message_id' => 1, 'date' => time(), 'from' => ['id' => $member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'chat' => ['id' => $member->telegram_id, 'type' => 'private'],
            'refunded_payment' => ['currency' => 'XTR', 'total_amount' => 10, 'invoice_payload' => 'lv1:bogus', 'telegram_payment_charge_id' => 'early-um'],
        ]]);
        $this->sendUpdate(['update_id' => $this->nextUpdateId(), 'message' => [
            'message_id' => 2, 'date' => time(), 'from' => ['id' => $member->telegram_id, 'is_bot' => false, 'first_name' => 'T'],
            'chat' => ['id' => $member->telegram_id, 'type' => 'private'],
            'successful_payment' => ['currency' => 'XTR', 'total_amount' => 10, 'invoice_payload' => 'lv1:bogus', 'telegram_payment_charge_id' => 'early-um'],
        ]]);

        $this->assertSame('refunded', PaymentEvent::query()->where('event_key', 'pay:early-um')->value('status'));
        $this->assertSame('processed', PaymentEvent::query()->where('event_key', 'refund:early-um')->value('status'));
    }

    public function test_open_premium_from_the_console_is_in_the_financial_trail(): void
    {
        config(['app.debug' => false, 'lovmi.monetization.support_contact' => '@lovmi_support']);
        $this->fakeBotApi([
            'telegram.test/*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 1, 'is_bot' => true, 'username' => 'Lovmi_bot']]),
            'telegram.test/*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => '', 'allowed_updates' => ['pre_checkout_query', 'subscription']]]),
        ]);
        $this->artisan('lovmi:payments open-premium --force')->assertSuccessful();

        $this->assertTrue(FinancialAuditLog::query()->where('action', 'product.activate')->exists());
    }

    // --- dating flows -----------------------------------------------------------------------------

    public function test_a_reported_profile_never_comes_back_to_the_reporter(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        $reported = User::factory()->member([], ['interested_in' => 'men'])->create();
        app(ReportService::class)->create($viewer, $reported, ReportCategory::Fake, null, 'discovery');
        ProfileSkip::query()->delete();
        app(Settings::class)->set('discovery.skip_cooldown_days', 0, null);

        $this->assertNull(app(DiscoveryService::class)->next($viewer->fresh(['profile', 'preferences'])));
    }

    public function test_re_registering_does_not_escape_an_automatic_hold(): void
    {
        app(Settings::class)->set('moderation.auto_hide_reports', 2, null);
        $old = User::factory()->member()->create(['status' => 'deleted']);
        $new = User::factory()->member()->create(['identity_hash' => $old->identity_hash]);
        foreach (User::factory()->count(2)->member()->create() as $reporter) {
            Report::factory()->create(['reporter_id' => $reporter->id, 'reported_user_id' => $new->id, 'status' => 'pending']);
        }

        app(ReportService::class)->holdIfHeavilyReported($new);
        $this->assertSame(ModerationStatus::Held, $new->profile->fresh()->moderation_status);
    }

    public function test_older_profiles_keep_their_age_from_the_birth_date(): void
    {
        // Profiles created before ages were entered as a number: whole years from the real birth date.
        $profile = new Profile(['birth_date' => CarbonImmutable::today('UTC')->subYears(99)->subDays(40)]);
        $this->assertSame(99, $profile->age());
        $this->assertSame(ProfileService::AGE_OK, app(ProfileService::class)->classifyAge($profile->age()));
    }

    public function test_hidden_member_can_still_report_from_a_card(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'])->create(['status' => 'hidden']);
        $target = User::factory()->member()->create();
        $this->tap($viewer, 'd:report:'.$target->public_id);

        $this->assertNotSame([], $this->sentTexts($viewer));
        $this->assertNotSent('Your profile is hidden', $viewer);
    }

    public function test_terms_link_to_the_purchase_terms(): void
    {
        $member = User::factory()->member()->create();
        $this->sendText($member, '/terms');
        $this->assertStringContainsString('info:purchase', json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup'] ?? ''));
    }

    public function test_deletion_clears_contact_and_skip_columns(): void
    {
        $member = User::factory()->member()->create(['last_skipped_at' => now()]);
        app(AccountDeletionService::class)->delete($member);
        $member->refresh();

        $this->assertNull($member->contact_consent_at);
        $this->assertNull($member->contact_method);
        $this->assertNull($member->last_skipped_at);
    }

    // --- performance and security -----------------------------------------------------------------

    public function test_ad_views_are_not_counted_when_ads_are_off(): void
    {
        $member = User::factory()->member()->create();
        app(Features::class)->set('ads', 'disabled', null);
        $this->assertNull(app(AdService::class)->afterProfileView($member));
        $this->assertNull(app(DailyLikeAllowance::class)->todayRow($member));
    }

    public function test_exceptions_are_logged_without_bound_values(): void
    {
        $e = new QueryException('pgsql', 'insert into profiles (bio) values (?)', ['my private bio'], new \Exception('boom'));
        $described = RedactSecrets::scrubArray(['exception' => $e]);

        $this->assertStringNotContainsString('my private bio', json_encode($described));
        $this->assertStringContainsString('insert into profiles', $described['exception']['message']);
    }

    public function test_malformed_payment_log_has_no_telegram_id(): void
    {
        Log::spy();
        app(PaymentProcessor::class)->receivePayment(['telegram_payment_charge_id' => ''], 4242424242);
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'payment.malformed_successful_payment' && ! in_array(4242424242, $c, true));
    }
}
