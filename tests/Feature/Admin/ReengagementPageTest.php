<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\ReengagementPage;
use App\Models\AuditLog;
use App\Services\Metrics;
use App\Services\Reengagement;
use App\Services\Settings as SettingsService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

class ReengagementPageTest extends AdminTestCase
{
    public function test_analyst_sees_the_results_but_cannot_change_anything(): void
    {
        $metrics = app(Metrics::class);
        $metrics->increment('reengage_sent:inactive_5', 10);
        $metrics->increment('reengage_clicked:inactive_5', 4);
        $metrics->increment('reengage_returned:inactive_5', 5);
        $metrics->increment('reengage_sent:registration', 3);
        $metrics->increment('reengage_registered:registration', 2);
        $this->signIn('analyst');

        $this->get('/admin/re-engagement')->assertOk()
            ->assertSee('First inactivity message')->assertSee('40%')->assertSee('50%')
            ->assertSee('Incomplete registration')->assertSee('Registrations completed')
            ->assertDontSee('Save re-engagement settings');

        Livewire::test(ReengagementPage::class)->call('save')->assertForbidden();
    }

    public function test_period_filter_excludes_older_days(): void
    {
        DB::table('metric_counters')->insert(['day' => now()->subDays(40)->toDateString(), 'metric' => 'reengage_sent:like', 'value' => 7]);
        app(Metrics::class)->increment('reengage_sent:like', 2);
        $this->signIn('analyst');

        $page = Livewire::test(ReengagementPage::class);
        $this->assertSame(2, $page->instance()->stats()['like']['sent']);
        $page->set('results.period', 90);
        $this->assertSame(9, $page->instance()->stats()['like']['sent']);
        // A crafted value falls back to 30 days instead of failing.
        $page->set('results.period', 'x; drop');
        $this->assertSame(2, $page->instance()->stats()['like']['sent']);
    }

    public function test_switches_thresholds_and_texts_are_validated_saved_and_audited(): void
    {
        $admin = $this->signIn('super_admin');

        Livewire::test(ReengagementPage::class)
            ->assertSet('data.inactive_5.threshold', 5)
            ->set('data.inactive_5.threshold', 0)->call('save')->assertHasErrors(['data.inactive_5.threshold'])
            ->set('data.inactive_5.threshold', 91)->call('save')->assertHasErrors(['data.inactive_5.threshold'])
            ->set('data.inactive_5.threshold', 5)->set('data.inactive_5.en', str_repeat('a', 501))->call('save')->assertHasErrors(['data.inactive_5.en'])
            ->set('data.min_interval_days', 31)->call('save')->assertHasErrors(['data.min_interval_days']);
        $this->assertSame(5, app(Reengagement::class)->threshold('inactive_5'));

        Livewire::test(ReengagementPage::class)
            ->set('data.inactive_5.threshold', 6)
            ->set('data.inactive_5.ru', '  Мы скучаем!  ')
            ->set('data.like.enabled', false)
            ->set('data.registration.threshold', 48)
            ->set('data.min_interval_days', 3)
            ->call('save')->assertHasNoErrors();

        $engage = app(Reengagement::class);
        $engage->forget();
        $this->assertSame(6, $engage->threshold('inactive_5'));
        $this->assertSame('Мы скучаем!', $engage->text('inactive_5', 'ru'));
        $this->assertSame('💜 Your soulmate might already be on Lovmi. Discover new people! ✨', $engage->text('inactive_5', 'en'));
        $this->assertFalse($engage->enabled('like'));
        $this->assertSame(48, $engage->threshold('registration'));
        $this->assertSame(3, app(SettingsService::class)->int('reengagement.min_interval_days'));
        $this->assertAudited('reengagement.update', $admin->id);

        // Emptying a text brings the default back.
        Livewire::test(ReengagementPage::class)->set('data.inactive_5.ru', '')->call('save')->assertHasNoErrors();
        $engage->forget();
        $this->assertStringContainsString('вторая половинка', $engage->text('inactive_5', 'ru'));
    }

    /** Review round 9: saving unchanged texts in several languages is "nothing changed" (jsonb reorders keys). */
    public function test_saving_without_changes_writes_nothing(): void
    {
        $this->signIn('super_admin');
        Livewire::test(ReengagementPage::class)->set('data.inactive_5.ru', 'Привет')->set('data.inactive_5.hy', 'Բարև')->set('data.inactive_5.en', 'Hi')
            ->call('save')->assertHasNoErrors();
        $updated = DB::table('reengagement_campaigns')->where('key', 'inactive_5')->value('updated_at');
        $audits = AuditLog::query()->where('action', 'reengagement.update')->count();

        $this->travel(1)->minutes();
        Livewire::test(ReengagementPage::class)->call('save')->assertNotified('Nothing changed.');
        $this->assertSame($audits, AuditLog::query()->where('action', 'reengagement.update')->count());
        $this->assertEquals($updated, DB::table('reengagement_campaigns')->where('key', 'inactive_5')->value('updated_at'));
    }

    public function test_the_general_settings_page_does_not_show_the_reengagement_interval(): void
    {
        $this->signIn('super_admin');
        $this->get('/admin/settings')->assertOk()->assertDontSee('Reengagement');
    }

    public function test_ongoing_reminders_are_shown_with_their_failures_and_can_be_configured(): void
    {
        app(Metrics::class)->increment('reengage_sent:ongoing_likes', 8);
        app(Metrics::class)->increment('reengage_failed:ongoing_likes', 3);
        $admin = $this->signIn('super_admin');

        $this->get('/admin/re-engagement')->assertOk()->assertSee('Failed')
            ->assertSee('Ongoing reminder: a like is waiting')->assertSee('Ongoing reminder: new profiles')->assertSee('Ongoing reminder: people to discover');
        $this->assertSame(3, Livewire::test(ReengagementPage::class)->instance()->stats()['ongoing_likes']['failed']);

        Livewire::test(ReengagementPage::class)
            ->assertSet('data.ongoing_start_days', 14)->assertSet('data.ongoing_repeat_days', 30)
            ->set('data.ongoing_start_days', 0)->call('save')->assertHasErrors(['data.ongoing_start_days'])
            ->set('data.ongoing_start_days', 14)->set('data.ongoing_repeat_days', 6)->call('save')->assertHasErrors(['data.ongoing_repeat_days'])
            ->set('data.ongoing_repeat_days', 30)->set('data.ongoing_discover.hy_2', str_repeat('a', 501))->call('save')->assertHasErrors(['data.ongoing_discover.hy_2']);

        Livewire::test(ReengagementPage::class)
            ->set('data.ongoing_start_days', 12)
            ->set('data.ongoing_repeat_days', 21)
            ->set('data.ongoing_discover.hy_2', '  Կարոտել ենք  ')
            ->set('data.ongoing_likes.enabled', false)
            ->call('save')->assertHasNoErrors();

        $engage = app(Reengagement::class);
        $engage->forget();
        $this->assertSame(12, app(SettingsService::class)->int('reengagement.ongoing_start_days'));
        $this->assertSame(21, app(SettingsService::class)->int('reengagement.ongoing_repeat_days'));
        $this->assertSame('Կարոտել ենք', $engage->text('ongoing_discover', 'hy', 1));
        $this->assertStringContainsString('Lovmi', $engage->text('ongoing_discover', 'hy', 0));
        $this->assertFalse($engage->enabled('ongoing_likes'));
        $this->assertTrue($engage->enabled('ongoing_discover'));
        $this->assertAudited('reengagement.update', $admin->id);

        // Shown again as saved, and saving it unchanged writes nothing.
        Livewire::test(ReengagementPage::class)->assertSet('data.ongoing_discover.hy_2', 'Կարոտել ենք')
            ->call('save')->assertNotified('Nothing changed.');
    }
}
