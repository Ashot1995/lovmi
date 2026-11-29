<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Monetization\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\Monetization\Payments\Pages\ListPayments;
use App\Filament\Resources\Monetization\Payments\Pages\ViewPayment;
use App\Models\FinancialAuditLog;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Monetization\Balances;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class MonetizationPaymentsTest extends MonetizationTestCase
{
    protected bool $fakeTelegramOnSetUp = false;

    public function test_refund_returns_stars_through_telegram_and_removes_the_benefit(): void
    {
        $this->fakeTelegram();
        $admin = $this->signIn('super_admin');
        $member = $this->member();
        $payment = $this->payment($member, 'extra_likes_10');
        app(Balances::class)->credit($member->identity_hash, 'extra_likes', 10, 'purchase', $payment->id);

        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->callAction('refund', ['reason' => ''])->assertHasFormErrors(['reason']);
        $this->assertSame([], $this->telegramCalls('refundStarPayment'));

        Livewire::test(ViewPayment::class, ['record' => $payment->id])
            ->callAction('refund', ['reason' => 'Bought by mistake'])->assertHasNoFormErrors()
            ->assertNotified('Refunded: '.$payment->stars.' Stars returned through Telegram.');

        $calls = $this->telegramCalls('refundStarPayment');
        $this->assertCount(1, $calls);
        $this->assertEquals($member->telegram_id, $calls[0][1]['user_id']);
        $this->assertSame($payment->telegram_payment_charge_id, $calls[0][1]['telegram_payment_charge_id']);

        $payment = $payment->fresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame($payment->stars, $payment->refunded_stars);
        $refund = Refund::query()->where('payment_id', $payment->id)->sole();
        $this->assertSame('admin', $refund->source);
        $this->assertSame($admin->id, $refund->admin_user_id);
        $this->assertSame('Bought by mistake', $refund->reason);
        $this->assertSame(0, app(Balances::class)->get($member->identity_hash, 'extra_likes'));
        $this->assertAudited('payment.refund', $admin->id, $payment->id);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'refund.applied')->where('subject_id', $payment->id)->exists());

        // Details are visible on the view page; the action is gone.
        $this->get('/admin/payments/'.$payment->id)->assertOk()->assertSee('Bought by mistake')->assertSee('refund.applied')->assertSee('taken_back');
        Livewire::test(ViewPayment::class, ['record' => $payment->id])->assertActionHidden('refund');
    }

    public function test_telegram_refusal_changes_nothing_and_is_reported(): void
    {
        $this->telegramFails(400, 'Bad Request: CHARGE_ALREADY_REFUNDED');
        $this->signIn('super_admin');
        $member = $this->member();
        $payment = $this->payment($member, 'boost_30m');

        Livewire::test(ListPayments::class)
            ->callAction(TestAction::make('refund')->table($payment), ['reason' => 'Support request'])
            ->assertNotified('Telegram refused the refund. Nothing was changed.');

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(0, $payment->fresh()->refunded_stars);
        $this->assertDatabaseCount('refunds', 0);
        $failure = FinancialAuditLog::query()->where('action', 'refund.telegram_failed')->sole();
        $this->assertSame($payment->id, $failure->subject_id);
    }

    public function test_only_payments_refund_may_refund(): void
    {
        $this->fakeTelegram();
        $member = $this->member();
        $payment = $this->payment($member, 'boost_30m');
        $this->signIn('analyst');

        $this->get('/admin/payments')->assertForbidden();
        $this->get('/admin/payments/'.$payment->id)->assertForbidden();
        Livewire::test(ListPayments::class)->assertForbidden();
        $this->assertSame([], $this->telegramCalls('refundStarPayment'));
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_csv_export_streams_filtered_rows_without_identifiers(): void
    {
        $this->fakeTelegram();
        $admin = $this->signIn('super_admin');
        $member = $this->member();
        $boost = $this->payment($member, 'boost_30m');
        $likes = $this->payment($member, 'extra_likes_20');

        $csv = $this->exportCsv(Livewire::test(ListPayments::class)->callAction('exportCsv'));
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(3, $lines);
        $this->assertStringStartsWith('payment,paid_at_utc,member,product', $lines[0]);
        $this->assertStringContainsString($boost->public_id, $csv);
        $this->assertStringContainsString($likes->public_id, $csv);
        $this->assertStringContainsString($member->public_id, $csv);
        $this->assertStringNotContainsString($member->identity_hash, $csv);
        $this->assertStringNotContainsString((string) $member->telegram_id, $csv);
        $this->assertStringNotContainsString('identity_hash', $csv);
        $this->assertStringNotContainsString('telegram_user_id', $csv);
        $this->assertAudited('payments.export', $admin->id);

        $csv = $this->exportCsv(Livewire::test(ListPayments::class)->filterTable('kind', 'boost')->callAction('exportCsv'));
        $this->assertStringContainsString($boost->public_id, $csv);
        $this->assertStringNotContainsString($likes->public_id, $csv);
    }

    /** The export redirects to a signed download URL; fetching it returns the CSV once. */
    private function exportCsv($component): string
    {
        $url = $component->effects['redirect'] ?? null;
        $this->assertNotNull($url, 'the export did not redirect to a download');
        $response = $this->get($url)->assertOk();
        $csv = file_get_contents($response->baseResponse->getFile()->getPathname());

        return $csv;
    }

    public function test_export_download_needs_a_valid_signature_and_the_same_admin(): void
    {
        $this->fakeTelegram();
        $this->signIn('super_admin');
        $this->payment($this->member(), 'boost_30m');
        $url = Livewire::test(ListPayments::class)->callAction('exportCsv')->effects['redirect'];

        $this->get($url.'x')->assertForbidden();
        $this->signIn('super_admin');
        $this->get($url)->assertNotFound(); // another administrator's file
        $this->signIn('analyst');
        $this->get($url)->assertForbidden();
    }

    public function test_list_never_shows_identity_hash_or_telegram_user_id(): void
    {
        $this->fakeTelegram();
        $this->signIn('super_admin');
        $member = $this->member();
        $payment = $this->payment($member, 'boost_30m');

        $this->get('/admin/payments')->assertOk()->assertSee($payment->public_id)
            ->assertDontSee($member->identity_hash)->assertDontSee((string) $member->telegram_id);
        $this->get('/admin/payments/'.$payment->id)->assertOk()
            ->assertDontSee($member->identity_hash)->assertDontSee((string) $member->telegram_id);
    }

    public function test_payment_events_and_reconciliation(): void
    {
        $this->fakeTelegram(['telegram.test/*/getStarTransactions' => Http::response(['ok' => true, 'result' => ['transactions' => []]])]);
        $admin = $this->signIn('super_admin');
        $open = PaymentEvent::query()->create(['type' => 'payment', 'event_key' => 'pay:open', 'telegram_user_id' => 1, 'currency' => 'XTR', 'total_amount' => 25, 'status' => 'unmatched', 'error' => 'order not found']);
        $done = PaymentEvent::query()->create(['type' => 'payment', 'event_key' => 'pay:done', 'telegram_user_id' => 1, 'currency' => 'XTR', 'total_amount' => 25, 'status' => 'processed']);

        Livewire::test(ListPaymentEvents::class)
            ->assertCanSeeTableRecords([$open])->assertCanNotSeeTableRecords([$done])
            ->callAction('reconcile')->assertNotified('Reconciliation finished.');
        $this->assertCount(1, $this->telegramCalls('getStarTransactions'));
        $this->assertAudited('reconciliation.run', $admin->id);
        $this->assertTrue(FinancialAuditLog::query()->where('action', 'reconciliation.run')->exists());

        // Without a bot token it says so instead of failing.
        config(['telegram.bot_token' => '']);
        Livewire::test(ListPaymentEvents::class)->callAction('reconcile')->assertNotified('Telegram is not configured.');
        $this->assertCount(1, $this->telegramCalls('getStarTransactions'));
    }

    public function test_reconciliation_reports_a_telegram_error(): void
    {
        $this->telegramFails(401, 'Unauthorized');
        $this->signIn('super_admin');

        Livewire::test(ListPayments::class)->callAction('reconcile')->assertNotified('Reconciliation failed: Telegram returned an error.');
        $this->assertAudited('reconciliation.failed');
    }
}
