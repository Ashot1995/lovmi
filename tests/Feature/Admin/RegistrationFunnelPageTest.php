<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\RegistrationFunnel;
use App\Models\ConversationState;
use App\Models\RegistrationJourney;
use App\Models\User;
use App\Services\RegistrationTracker;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

class RegistrationFunnelPageTest extends AdminTestCase
{
    private function journey(array $attributes = []): RegistrationJourney
    {
        $user = User::factory()->create(['status' => 'registering']);

        return RegistrationJourney::query()->create($attributes + [
            'user_id' => $user->id, 'source' => 'tracked', 'locale' => 'en', 'country_code' => 'AM',
            'started_at' => now()->subHour(), 'last_activity_at' => now()->subMinutes(5), 'current_step' => 'age',
            'current_step_presented_at' => now()->subMinutes(5), 'furthest_step_index' => RegistrationTracker::index('age'),
        ]);
    }

    private function started(Testable $page): int
    {
        return (fn () => $this->stats()->summary()['started'])->call($page->instance());
    }

    public function test_analyst_sees_aggregates_but_no_member_list(): void
    {
        $journey = $this->journey();
        $this->signIn('analyst');

        $this->get('/admin/registration-funnel')->assertOk()
            ->assertSee('Started registration')->assertSee('Telegram contact')->assertSee('Drop-off')
            ->assertDontSee($journey->user->public_id);
    }

    public function test_moderator_sees_incomplete_registrations_with_step_and_activity(): void
    {
        $ongoing = $this->journey();
        $abandoned = $this->journey(['last_activity_at' => now()->subDays(3), 'locale' => 'ru']);
        $completed = $this->journey(['completed_at' => now()]);
        $this->signIn('moderator');

        $page = Livewire::test(RegistrationFunnel::class)->loadTable();
        $page->assertCanSeeTableRecords([$ongoing, $abandoned]);
        $page->assertCanNotSeeTableRecords([$completed]);
        $page->filterTable('status', 'abandoned');
        $page->assertCanSeeTableRecords([$abandoned]);
        $page->assertCanNotSeeTableRecords([$ongoing]);
        $page->filterTable('status', 'completed');
        $page->assertCanSeeTableRecords([$completed]);
        $page->resetTableFilters();
        $page->set('funnel.locale', 'ru');
        $page->assertCanSeeTableRecords([$abandoned]);
        $page->assertCanNotSeeTableRecords([$ongoing]);
    }

    /** Regression: filter closures must take the table query as $query, or Filament injects an unrelated builder. */
    public function test_started_date_filter_limits_the_list(): void
    {
        $old = $this->journey(['started_at' => now()->subDays(10)]);
        $recent = $this->journey();
        $this->signIn('moderator');

        Livewire::test(RegistrationFunnel::class)->loadTable()
            ->set('funnel.from', now()->subDays(2)->toDateString())
            ->assertCanSeeTableRecords([$recent])->assertCanNotSeeTableRecords([$old]);
    }

    /** Regression (review round 5, pass 1): the funnel filters are usable without users.view. */
    public function test_analyst_can_filter_the_aggregates(): void
    {
        foreach (range(1, 5) as $_) {
            $this->journey(['locale' => 'ru', 'current_step' => 'name', 'furthest_step_index' => RegistrationTracker::index('name')]);
        }
        $this->journey();
        $this->journey();
        $this->signIn('analyst');

        $this->get('/admin/registration-funnel')->assertOk()->assertSee('Started from');
        $page = Livewire::test(RegistrationFunnel::class);
        $this->assertSame(7, $this->started($page));
        $page->set('funnel.locale', 'ru');
        $this->assertSame(5, $this->started($page));
        $page->set('funnel.from', now()->addDay()->toDateString());
        $this->assertSame(0, $this->started($page));
    }

    /** Regression: crafted, malformed filter dates are ignored instead of causing a server error. */
    public function test_malformed_filter_date_is_ignored(): void
    {
        $journey = $this->journey();
        $this->signIn('moderator');

        Livewire::test(RegistrationFunnel::class)->loadTable()
            ->set('funnel.from', 'not-a-date')->set('funnel.until', '2026-02-31')
            ->assertOk()->assertCanSeeTableRecords([$journey]);
    }

    public function test_analyst_cannot_load_the_member_list_through_livewire(): void
    {
        $journey = $this->journey();
        $this->signIn('analyst');

        Livewire::test(RegistrationFunnel::class)->loadTable()->assertCanNotSeeTableRecords([$journey]);
    }

    public function test_threshold_is_editable_in_settings(): void
    {
        $this->signIn('super_admin');
        $this->get('/admin/settings')->assertOk()->assertSee('Registration abandoned after (hours)');
    }

    public function test_backfill_uses_only_stored_facts(): void
    {
        $completed = $this->member(['registered_at' => now()->subDays(10)]);
        $unfinished = User::factory()->create(['status' => 'registering']);
        ConversationState::query()->create(['user_id' => $unfinished->id, 'flow' => 'registration', 'step' => 'photos', 'data' => []]);
        $neverStarted = User::factory()->create(['status' => 'registering']);
        RegistrationJourney::query()->delete();

        $migration = require database_path('migrations/2026_12_01_000001_create_registration_tracking.php');
        (fn () => $this->backfill())->call($migration);

        $this->assertSame('backfill', RegistrationJourney::query()->where('user_id', $completed->id)->value('source'));
        $this->assertNotNull(RegistrationJourney::query()->where('user_id', $completed->id)->value('completed_at'));
        $row = RegistrationJourney::query()->where('user_id', $unfinished->id)->sole();
        $this->assertSame('photos', $row->current_step);
        $this->assertNull($row->current_step_presented_at, 'when the step was shown is not known');
        $this->assertNull($row->furthest_step_index, 'step history is not invented');
        $this->assertFalse(RegistrationJourney::query()->where('user_id', $neverStarted->id)->exists());
        $this->assertSame(0, DB::table('registration_step_visits')->count());
    }

    /** Regression (pass 2): narrow filters must not single out one person for roles without users.view. */
    public function test_small_filtered_cells_are_hidden_from_analysts(): void
    {
        $this->journey(['country_code' => 'IS', 'ended_at' => now(), 'ended_reason' => 'underage']);
        foreach (range(1, 5) as $_) {
            $this->journey();
        }

        $this->signIn('analyst');
        Livewire::test(RegistrationFunnel::class)->assertSee('Drop-off')->assertDontSee('Too few registrations')
            ->set('funnel.country', 'IS')->assertSee('Too few registrations')->assertDontSee('Drop-off');

        $this->signIn('moderator');
        Livewire::test(RegistrationFunnel::class)->set('funnel.country', 'IS')->assertSee('Drop-off');
    }

    /** Regression (pass 2): crafted filter state of the wrong type is ignored instead of causing a 500. */
    public function test_crafted_filter_types_do_not_break_the_page(): void
    {
        $journey = $this->journey();
        $this->signIn('moderator');

        Livewire::test(RegistrationFunnel::class)->loadTable()
            ->set('tableFilters.status.value', ['x'])->assertOk()
            ->set('tableFilters.step.value', ['age', 'name'])->assertOk()
            ->set('funnel', 'abc')->assertOk()->assertCanSeeTableRecords([$journey]);
    }

    /** Regression (pass 1): the summary is computed once per render, not once per figure. */
    public function test_summary_query_runs_once_per_render(): void
    {
        $this->journey();
        $this->signIn('analyst');
        DB::enableQueryLog();
        $this->get('/admin/registration-funnel')->assertOk();
        $summaries = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'AS welcome_only'))->count();

        $this->assertSame(1, $summaries);
    }

    /** Regression (pass 3): one person's repeated attempts must not lift a filtered cell over the threshold. */
    public function test_small_cell_counts_people_not_attempts(): void
    {
        $person = User::factory()->create(['status' => 'registering']);
        $previous = null;
        $root = null;
        foreach (range(1, 4) as $_) {
            $previous = RegistrationJourney::query()->create(['user_id' => $person->id, 'continues_journey_id' => $previous?->id,
                'root_journey_id' => $root, 'source' => 'tracked', 'country_code' => 'IS', 'started_at' => now(), 'last_activity_at' => now(),
                'current_step' => 'age', 'furthest_step_index' => 4, 'ended_at' => now(), 'ended_reason' => 'restarted']);
            $root ??= $previous->id;
        }
        $this->journey(['user_id' => $person->id, 'continues_journey_id' => $previous->id, 'root_journey_id' => $root, 'country_code' => 'IS',
            'ended_at' => now(), 'ended_reason' => 'underage']);
        foreach (range(1, 6) as $_) {
            $this->journey();
        }
        $this->signIn('analyst');

        Livewire::test(RegistrationFunnel::class)->set('funnel.country', 'IS')->assertSee('Too few')->assertDontSee('Drop-off');
    }
}
