<?php

namespace Tests\Feature\Bot;

use App\Filament\Support\RegistrationFunnelStats;
use App\Models\RegistrationJourney;
use App\Models\RegistrationStepVisit;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\RegistrationTracker;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Registration funnel tracking: every question is recorded when shown, abandonment is configurable. */
class RegistrationFunnelTest extends TestCase
{
    use RefreshDatabase;

    private const TG = 7000001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
    }

    private function user(): User
    {
        return User::query()->where('telegram_id', self::TG)->firstOrFail();
    }

    private function journey(): RegistrationJourney
    {
        return RegistrationJourney::query()->where('user_id', $this->user()->id)->sole();
    }

    /** @return list<string> */
    private function visitedSteps(): array
    {
        return RegistrationStepVisit::query()->where('journey_id', $this->journey()->id)->orderBy('id')->pluck('step')->all();
    }

    private function startUntilName(): void
    {
        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:en');
        $this->tap(self::TG, 'reg:accept');
    }

    public function test_each_question_is_recorded_when_it_is_shown(): void
    {
        $this->sendText(self::TG, '/start');
        $journey = $this->journey();
        $this->assertSame('welcome', $journey->current_step, 'the welcome message counts as shown');
        $this->assertSame('tracked', $journey->source);

        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:en');
        $this->tap(self::TG, 'reg:accept');

        $this->assertSame(['welcome', 'language', 'consent', 'name'], $this->visitedSteps());
        $journey = $this->journey();
        $this->assertSame('name', $journey->current_step);
        $this->assertNotNull($journey->current_step_presented_at);
        $this->assertSame('en', $journey->locale);
        // Earlier visits are closed as "advanced"; the one waiting for an answer is open.
        $this->assertSame(3, RegistrationStepVisit::query()->where('outcome', 'advanced')->count());
        $this->assertSame(1, RegistrationStepVisit::query()->whereNull('left_at')->count());
    }

    public function test_invalid_answers_do_not_create_extra_visits_but_count_as_activity(): void
    {
        $this->startUntilName();
        $this->sendText(self::TG, 'Anna');
        $this->travel(5)->minutes();
        $this->sendText(self::TG, 'not a number');
        $this->sendText(self::TG, '150');

        $this->assertSame(['welcome', 'language', 'consent', 'name', 'age'], $this->visitedSteps());
        $this->assertTrue($this->journey()->last_activity_at->gt(now()->subMinute()));
    }

    public function test_time_at_a_step_is_measured_from_showing_the_question(): void
    {
        $this->startUntilName();
        $this->travel(90)->seconds();
        $this->sendText(self::TG, 'Anna');

        $nameVisit = RegistrationStepVisit::query()->where('step', 'name')->sole();
        $this->assertSame('advanced', $nameVisit->outcome);
        $this->assertSame(90, (int) $nameVisit->presented_at->diffInSeconds($nameVisit->left_at));

        $row = collect((new RegistrationFunnelStats)->steps())->firstWhere('step', 'name');
        $this->assertSame(1, $row['reached']);
        $this->assertSame(1, $row['completed']);
        $this->assertSame(90, $row['avg_seconds']);
    }

    public function test_ongoing_and_abandoned_use_the_configurable_threshold(): void
    {
        $this->startUntilName();
        app(Settings::class)->set('registration.abandon_after_hours', 6, null);

        $this->travel(5)->hours();
        $stats = (new RegistrationFunnelStats)->summary();
        $this->assertSame([1, 0], [$stats['ongoing'], $stats['abandoned']]);

        $this->travel(2)->hours();
        $stats = (new RegistrationFunnelStats)->summary();
        $this->assertSame([0, 1], [$stats['ongoing'], $stats['abandoned']]);
        $name = collect((new RegistrationFunnelStats)->steps())->firstWhere('step', 'name');
        $this->assertSame(['reached' => 1, 'completed' => 0, 'stopped' => 1, 'abandoned' => 1],
            array_intersect_key($name, array_flip(['reached', 'completed', 'stopped', 'abandoned'])));
        $this->assertSame(100.0, $name['dropoff']);
    }

    public function test_a_user_who_only_saw_the_welcome_is_shown_but_not_counted_as_started(): void
    {
        $this->sendText(self::TG, '/start');
        $stats = new RegistrationFunnelStats;

        $this->assertSame(0, $stats->summary()['started']);
        $welcome = collect($stats->steps())->firstWhere('step', 'welcome');
        $this->assertSame(1, $welcome['reached']);
        $this->assertSame(1, $welcome['stopped']);
    }

    public function test_cancel_restart_and_completion_end_the_journey(): void
    {
        $this->startUntilName();
        $this->tap(self::TG, 'reg:cancel_yes');
        $this->assertSame('cancelled', RegistrationJourney::query()->latest('id')->first()->ended_reason);

        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'reg:restart');
        $this->assertSame(1, RegistrationJourney::query()->where('ended_reason', 'restarted')->count());
        $this->assertSame(1, RegistrationJourney::query()->whereNull('ended_at')->whereNull('completed_at')->count(), 'one open journey');

        $member = User::factory()->member()->create();
        app(RegistrationTracker::class)->presented($member, 'name');
        $this->assertSame(0, RegistrationJourney::query()->where('user_id', $member->id)->count(), 'members are never tracked');
    }

    public function test_completion_is_recorded_at_publish(): void
    {
        $user = User::factory()->create(['status' => 'registering']);
        app(RegistrationTracker::class)->presented($user, 'preview');
        app(RegistrationTracker::class)->completed($user);

        $journey = RegistrationJourney::query()->sole();
        $this->assertNotNull($journey->completed_at);
        $this->assertSame('completed', RegistrationStepVisit::query()->sole()->outcome);
    }

    /** Regression: the 30-day prune must not turn an abandoned registration into an "ended" one. */
    public function test_pruned_registration_stays_abandoned_while_self_deletion_ends_it(): void
    {
        $this->startUntilName();
        $this->travel(31)->days();
        $this->assertSame(1, app(AccountDeletionService::class)->pruneAbandonedRegistrations(30));

        $journey = RegistrationJourney::query()->sole();
        $this->assertNull($journey->ended_at);
        $this->assertSame(1, (new RegistrationFunnelStats)->summary()['abandoned']);

        $other = User::factory()->create(['status' => 'registering']);
        app(RegistrationTracker::class)->presented($other, 'age');
        app(AccountDeletionService::class)->delete($other);
        $this->assertSame('deleted', RegistrationJourney::query()->where('user_id', $other->id)->value('ended_reason'));
    }

    public function test_deleting_an_unfinished_registration_keeps_an_anonymous_journey(): void
    {
        $this->startUntilName();
        $user = $this->user();
        $user->delete();

        $journey = RegistrationJourney::query()->sole();
        $this->assertNull($journey->user_id);
        $this->assertSame(1, (new RegistrationFunnelStats)->summary()['started']);
    }

    /** Steps a journey through the tracker directly; returns it. */
    private function walk(array $steps, ?callable $after = null): RegistrationJourney
    {
        $user = User::factory()->create(['status' => 'registering']);
        foreach ($steps as $step) {
            if ($step === 'RESTART') {
                app(RegistrationTracker::class)->ended($user, 'restarted');

                continue;
            }
            app(RegistrationTracker::class)->presented($user, $step);
        }
        $after && $after($user);

        return RegistrationJourney::query()->where('user_id', $user->id)->latest('id')->first();
    }

    /** @param  array<string, mixed>  $row */
    private function assertConsistent(array $row): void
    {
        $this->assertSame($row['reached'], $row['completed'] + $row['stopped'], $row['step'].': reached = completed + stopped');
        $this->assertSame($row['stopped'], $row['ongoing'] + $row['abandoned'] + $row['ended'], $row['step'].': stopped = ongoing + abandoned + ended');
    }

    /** Regression (review round 5, pass 1): a restart skips the welcome message and must not count as completing it. */
    public function test_restart_does_not_inflate_the_welcome_step(): void
    {
        foreach (range(1, 3) as $_) {
            $this->walk(['welcome']);
        }
        foreach (range(1, 2) as $_) {
            $this->walk(['welcome', 'language', 'consent']);
        }
        foreach (range(1, 2) as $_) {
            $this->walk(['welcome', 'language', 'RESTART', 'language', 'consent']);
        }

        $rows = collect((new RegistrationFunnelStats)->steps())->keyBy('step');
        $this->assertSame(['reached' => 7, 'completed' => 4, 'stopped' => 3],
            array_intersect_key($rows['welcome'], array_flip(['reached', 'completed', 'stopped'])));
        $this->assertSame(42.9, $rows['welcome']['dropoff']);
        $rows->each(fn (array $row) => $this->assertConsistent($row));
    }

    /** Regression: summary buckets split "started" exactly; welcome-only, restarts and backfill are kept apart. */
    public function test_summary_buckets_add_up_and_rates_use_tracked_registrations(): void
    {
        $this->walk(['welcome']);                                    // welcome only
        $this->walk(['welcome', 'language', 'RESTART', 'language']); // one person, counted once
        $this->walk(['welcome', 'language', 'consent', 'name', 'age', 'gender', 'interest', 'location', 'photos', 'bio', 'intention', 'contact', 'preview'],
            fn (User $u) => app(RegistrationTracker::class)->completed($u));
        $this->walk(['welcome', 'language'], fn (User $u) => app(RegistrationTracker::class)->ended($u, 'cancelled'));
        $stale = $this->walk(['welcome', 'language', 'consent']);
        $stale->update(['last_activity_at' => now()->subDays(3)]);
        // Backfilled history: completed, never part of the rates.
        RegistrationJourney::query()->create(['source' => 'backfill', 'started_at' => now()->subYear(), 'last_activity_at' => now()->subYear(), 'completed_at' => now()->subYear()]);

        $s = (new RegistrationFunnelStats)->summary();
        $this->assertSame(['started' => 5, 'completed' => 2, 'ongoing' => 1, 'abandoned' => 1, 'ended' => 1, 'welcome_only' => 1, 'restarts' => 1],
            array_intersect_key($s, array_flip(['started', 'completed', 'ongoing', 'abandoned', 'ended', 'welcome_only', 'restarts'])));
        $this->assertSame($s['started'], $s['completed'] + $s['ongoing'] + $s['abandoned'] + $s['ended']);
        $this->assertSame(4, $s['tracked_started']);
        $this->assertSame([25.0, 25.0, 25.0], [$s['completion_rate'], $s['abandonment_rate'], $s['ended_rate']]);
    }

    /** Regression: going back (or editing from the preview) is not mixed into the time at a step. */
    public function test_step_time_uses_the_first_pass_only(): void
    {
        $user = User::factory()->create(['status' => 'registering']);
        $t = app(RegistrationTracker::class);
        $t->presented($user, 'language');
        $t->presented($user, 'name');
        $this->travel(30)->seconds();
        $t->presented($user, 'age');
        $t->presented($user, 'name');   // went back in the same second (timestamps have whole seconds)
        $this->travel(500)->seconds();
        $t->presented($user, 'age');

        $name = collect((new RegistrationFunnelStats)->steps())->firstWhere('step', 'name');
        $this->assertSame(30, $name['avg_seconds']);
    }

    /** Regression (pass 2): a first visit that went back is not replaced by the later, shorter revisit. */
    public function test_preview_time_is_not_taken_from_a_revisit_after_editing(): void
    {
        $edited = $this->walk(['welcome', 'language']);
        $user = $edited->user;
        $t = app(RegistrationTracker::class);
        $t->presented($user, 'preview');
        $this->travel(100)->seconds();
        $t->presented($user, 'name');      // reg:edit → name
        $t->presented($user, 'preview');
        $this->travel(7)->seconds();
        $t->completed($user);

        $this->assertNull(collect((new RegistrationFunnelStats)->steps())->firstWhere('step', 'preview')['avg_seconds'],
            'the only first preview visit went back: no time is reported rather than the 7 s revisit');
    }

    /** Regression (pass 2): cancelling and registering again is one person, like a restart. */
    public function test_cancel_then_register_again_counts_the_person_once(): void
    {
        $journey = $this->walk(['welcome', 'language', 'consent'], fn (User $u) => app(RegistrationTracker::class)->ended($u, 'cancelled'));
        $user = $journey->user;
        foreach (['welcome', 'language', 'preview'] as $step) {
            app(RegistrationTracker::class)->presented($user, $step);
        }
        app(RegistrationTracker::class)->completed($user);
        $this->walk(['welcome', 'language'], fn (User $u) => app(RegistrationTracker::class)->ended($u, 'cancelled'));

        $s = (new RegistrationFunnelStats)->summary();
        $this->assertSame([2, 1, 1, 1], [$s['started'], $s['completed'], $s['ended'], $s['restarts']]);
        $this->assertSame(50.0, $s['completion_rate']);
    }

    /** Regression (pass 2): a registration first seen mid-way began before tracking and stays out of the step table. */
    public function test_registration_first_seen_mid_way_is_not_counted_as_tracked(): void
    {
        $user = User::factory()->create(['status' => 'registering']);
        app(RegistrationTracker::class)->presented($user, 'photos');

        $this->assertSame('backfill', RegistrationJourney::query()->sole()->source);
        $this->assertSame(0, collect((new RegistrationFunnelStats)->steps())->sum('reached'));
    }

    /** Regression: when data is missing, the preview is not shown and must not be recorded as reached. */
    public function test_preview_is_recorded_only_when_it_is_shown(): void
    {
        $this->startUntilName();
        $this->sendText(self::TG, 'Anna');
        $user = $this->user();
        $user->conversationState()->update(['step' => 'preview']);
        $this->tap(self::TG, 'reg:resume');

        $this->assertNotContains('preview', $this->visitedSteps());
        $this->assertSame(RegistrationTracker::index('age'), $this->journey()->furthest_step_index);
    }

    /** Regression: a backfilled unfinished registration opens a visit when its step is shown again. */
    public function test_backfilled_journey_records_the_resumed_step(): void
    {
        $user = User::factory()->create(['status' => 'registering']);
        RegistrationJourney::query()->create(['user_id' => $user->id, 'source' => 'backfill', 'started_at' => now()->subDay(),
            'last_activity_at' => now()->subDay(), 'current_step' => 'photos']);
        app(RegistrationTracker::class)->presented($user, 'photos');

        $journey = RegistrationJourney::query()->sole();
        $this->assertNotNull($journey->current_step_presented_at);
        $this->assertSame(1, RegistrationStepVisit::query()->where('journey_id', $journey->id)->whereNull('left_at')->count());
        $this->assertSame([], collect((new RegistrationFunnelStats)->steps())->where('reached', '>', 0)->all(), 'backfill stays out of the step table');
    }

    /** Regression: /start while a registration is in progress counts as activity. */
    public function test_start_during_registration_refreshes_activity(): void
    {
        $this->startUntilName();
        $this->sendText(self::TG, 'Anna');
        $this->travel(2)->days();
        $this->sendText(self::TG, '/start');

        $this->assertTrue($this->journey()->last_activity_at->gt(now()->subMinute()));
    }

    /** Regression: the under-18 lock ends the journey (recorded after the lock is committed). */
    public function test_underage_lock_ends_the_journey(): void
    {
        $this->startUntilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '16');
        $this->tap(self::TG, 'reg:agek:yes');

        $this->assertSame('underage', RegistrationJourney::query()->sole()->ended_reason);
    }

    /** Regression (pass 3): cancelling and later only seeing the welcome again keeps the cancelled start. */
    public function test_cancel_then_welcome_only_keeps_the_cancelled_start(): void
    {
        $journey = $this->walk(['welcome', 'language', 'consent', 'name'], fn (User $u) => app(RegistrationTracker::class)->ended($u, 'cancelled'));
        app(RegistrationTracker::class)->presented($journey->user, 'welcome');

        $s = (new RegistrationFunnelStats)->summary();
        // The same person: counted once, as started and ended, not again as "welcome only".
        $this->assertSame([1, 1, 0, 0], [$s['started'], $s['ended'], $s['welcome_only'], $s['restarts']]);
    }

    /** Regression (pass 3): a later attempt outside the filtered period does not hide the cancelled one. */
    public function test_cancelled_attempt_is_kept_when_the_later_attempt_is_outside_the_filters(): void
    {
        $journey = $this->walk(['welcome', 'language', 'consent'], fn (User $u) => app(RegistrationTracker::class)->ended($u, 'cancelled'));
        $this->travel(3)->days();
        app(RegistrationTracker::class)->presented($journey->user, 'welcome');
        app(RegistrationTracker::class)->presented($journey->user, 'language');

        $all = (new RegistrationFunnelStats)->summary();
        $this->assertSame([1, 1], [$all['started'], $all['restarts']], 'one person overall');
        $period = (new RegistrationFunnelStats(['until' => now()->subDays(2)->toDateString()]))->summary();
        $this->assertSame([1, 1, 0], [$period['started'], $period['ended'], $period['restarts']]);
    }

    /** Regression (pass 4): a restart in a later period does not remove the person from the earlier one. */
    public function test_restart_in_a_later_period_keeps_the_earlier_start(): void
    {
        $journey = $this->walk(['welcome', 'language', 'consent']);
        $this->travel(3)->days();
        app(RegistrationTracker::class)->ended($journey->user, 'restarted');
        app(RegistrationTracker::class)->presented($journey->user, 'language');

        $this->assertSame(1, (new RegistrationFunnelStats)->summary()['started'], 'one person overall');
        $period = (new RegistrationFunnelStats(['until' => now()->subDays(2)->toDateString()]))->summary();
        $this->assertSame([1, 0], [$period['started'], $period['restarts']]);
    }

    /** Regression (pass 4): purging the account (user_id set to NULL) does not change past figures. */
    public function test_figures_do_not_change_when_the_account_row_is_purged(): void
    {
        $journey = $this->walk(['welcome', 'language', 'consent'], fn (User $u) => app(RegistrationTracker::class)->ended($u, 'cancelled'));
        foreach (['welcome', 'language', 'name'] as $step) {
            app(RegistrationTracker::class)->presented($journey->user, $step);
        }
        $before = (new RegistrationFunnelStats)->summary();
        $journey->user->forceDelete();

        $this->assertSame(0, RegistrationJourney::query()->whereNotNull('user_id')->count());
        $this->assertSame($before, (new RegistrationFunnelStats)->summary());
        $this->assertSame(1, $before['started']);
    }

    /** Regression (pass 4): a threshold above the 30-day prune cannot show pruned registrations as ongoing. */
    public function test_pruned_registration_is_never_ongoing_whatever_the_threshold(): void
    {
        $this->startUntilName();
        app(Settings::class)->set('registration.abandon_after_hours', 2160, null);
        $this->assertSame(720, RegistrationFunnelStats::abandonAfterHours());
        $this->travel(31)->days();
        app(AccountDeletionService::class)->pruneAbandonedRegistrations(30);

        $s = (new RegistrationFunnelStats)->summary();
        $this->assertSame([0, 1], [$s['ongoing'], $s['abandoned']]);
    }

    /** The continuation links of existing rows are derived from stored rows only. */
    public function test_continuation_links_are_backfilled_from_stored_rows(): void
    {
        $user = User::factory()->create(['status' => 'registering']);
        $make = fn (array $a) => RegistrationJourney::query()->create($a + ['user_id' => $user->id, 'source' => 'tracked',
            'started_at' => now(), 'last_activity_at' => now(), 'furthest_step_index' => 2]);
        $a = $make(['ended_at' => now(), 'ended_reason' => 'cancelled']);
        $b = $make(['ended_at' => now(), 'ended_reason' => 'deleted']);
        $c = $make(['completed_at' => now()]);
        $d = $make(['ended_at' => now(), 'ended_reason' => 'restarted']);
        $e = $make([]);
        RegistrationJourney::query()->update(['continues_journey_id' => null]);

        $migration = require database_path('migrations/2026_12_01_000002_add_continues_journey_to_registration_journeys.php');
        Schema::table('registration_journeys', function ($t) {
            $t->dropColumn('root_journey_id');
            $t->dropConstrainedForeignId('continues_journey_id');
        });
        $migration->up();

        $links = RegistrationJourney::query()->orderBy('id')->pluck('continues_journey_id', 'id')->all();
        $this->assertSame([$a->id => null, $b->id => $a->id, $c->id => null, $d->id => null, $e->id => $d->id], $links);
        $roots = RegistrationJourney::query()->orderBy('id')->pluck('root_journey_id', 'id')->all();
        $this->assertSame([$a->id => null, $b->id => $a->id, $c->id => null, $d->id => null, $e->id => $d->id], $roots);
    }

    /** Regression (pass 5): one person restarting with alternating languages counts once under a language filter. */
    public function test_one_person_counts_once_under_a_language_filter(): void
    {
        $user = User::factory()->create(['status' => 'registering']);
        $t = app(RegistrationTracker::class);
        foreach (range(1, 9) as $i) {
            $user->forceFill(['locale' => $i % 2 ? 'en' : 'ru'])->save();
            $t->presented($user, 'language');
            $t->presented($user, 'consent');
            if ($i < 9) {
                $t->ended($user, 'restarted');
            }
        }

        $this->assertSame(1, (new RegistrationFunnelStats)->summary()['started']);
        $en = (new RegistrationFunnelStats(['locale' => 'en', 'from' => today()->toDateString(), 'until' => today()->toDateString()]))->summary();
        $this->assertSame([1, 0, 1], [$en['started'], $en['ended'], $en['ongoing']]);
        $ru = (new RegistrationFunnelStats(['locale' => 'ru']))->summary();
        $this->assertSame([1, 1], [$ru['started'], $ru['ended']], 'in Russian the person last restarted');
    }

    /** Regression (pass 5): the effective threshold never exceeds the prune window, even if that is shortened. */
    public function test_threshold_follows_a_shorter_prune_window(): void
    {
        config(['lovmi.retention.abandoned_registration_days' => 10]);
        app(Settings::class)->set('registration.abandon_after_hours', 720, null);

        $this->assertSame(240, RegistrationFunnelStats::abandonAfterHours());
    }
}
