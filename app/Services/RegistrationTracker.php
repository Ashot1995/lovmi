<?php

namespace App\Services;

use App\Models\RegistrationJourney;
use App\Models\RegistrationStepVisit;
use App\Models\User;
use App\Telegram\Handlers\RegistrationFlow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Records registration progress for the admin "Registration funnel": when each step's question is shown,
 * when the member moves on, completes, cancels, restarts or is locked out. Stores no answers and no names;
 * only language, country (once known) and timestamps. Tracking never breaks registration: failures are
 * swallowed and reported.
 */
class RegistrationTracker
{
    /** The welcome message (before "Create profile"), then the real registration steps from the code. */
    public static function steps(): array
    {
        return ['welcome', ...RegistrationFlow::STEPS];
    }

    public static function index(string $step): ?int
    {
        $i = array_search($step, self::steps(), true);

        return $i === false ? null : $i;
    }

    /** A step's question was shown. Re-showing the current step (invalid answer, resume) only refreshes activity. */
    public function presented(User $user, string $step): void
    {
        $index = self::index($step);
        if ($index === null || $user->isMember()) {
            return;
        }
        $this->safely(function () use ($user, $step, $index) {
            DB::transaction(function () use ($user, $step, $index) {
                $journey = $this->open($user, create: true, firstIndex: $index);
                $now = now();
                // A backfilled journey knows its step but not when it was shown: the next showing opens a visit.
                if ($journey->current_step === $step && $journey->current_step_presented_at !== null) {
                    $journey->update(['last_activity_at' => $now] + $this->facts($user));

                    return;
                }
                $this->closeVisit($journey, $index > (int) self::index((string) $journey->current_step) ? 'advanced' : 'back');
                RegistrationStepVisit::query()->create(['journey_id' => $journey->id, 'step' => $step, 'step_index' => $index, 'presented_at' => $now]);
                $journey->update([
                    'current_step' => $step,
                    'current_step_presented_at' => $now,
                    'furthest_step_index' => max((int) $journey->furthest_step_index, $index),
                    'last_activity_at' => $now,
                ] + $this->facts($user));
            });
        });
    }

    /** Any registration answer or button: keeps the journey "ongoing" (abandonment is measured from here). */
    public function activity(User $user): void
    {
        if ($user->isMember()) {
            return;
        }
        $this->safely(fn () => RegistrationJourney::query()->where('user_id', $user->id)->whereNull('completed_at')->whereNull('ended_at')
            ->update(['last_activity_at' => now(), 'updated_at' => now()]));
    }

    /** The member chose "Skip" at an optional step (photos): marked on the visit that is open there. */
    public function skipped(User $user, string $step): void
    {
        if ($user->isMember()) {
            return;
        }
        $this->safely(fn () => RegistrationStepVisit::query()->where('step', $step)->whereNull('left_at')
            ->whereIn('journey_id', RegistrationJourney::query()->where('user_id', $user->id)->whereNull('completed_at')->whereNull('ended_at')->select('id'))
            ->update(['skipped' => true]));
    }

    public function completed(User $user): void
    {
        $this->safely(function () use ($user) {
            DB::transaction(function () use ($user) {
                $journey = $this->open($user, create: false);
                if ($journey === null) {
                    return;
                }
                $this->closeVisit($journey, 'completed');
                $journey->update(['completed_at' => now(), 'last_activity_at' => now()] + $this->facts($user));
            });
        });
        app(Reengagement::class)->registered($user);
    }

    /** @param  'cancelled'|'restarted'|'underage'|'deleted'  $reason */
    public function ended(User $user, string $reason): void
    {
        $this->safely(function () use ($user, $reason) {
            DB::transaction(function () use ($user, $reason) {
                $journey = $this->open($user, create: false);
                if ($journey === null) {
                    return;
                }
                $this->closeVisit($journey, 'ended');
                $journey->update(['ended_at' => now(), 'ended_reason' => $reason, 'last_activity_at' => now()]);
            });
        });
    }

    private function open(User $user, bool $create, ?int $firstIndex = null): ?RegistrationJourney
    {
        $journey = RegistrationJourney::query()->where('user_id', $user->id)->whereNull('completed_at')->whereNull('ended_at')
            ->lockForUpdate()->first();
        if ($journey !== null || ! $create) {
            return $journey;
        }
        // Every registration begins at the welcome message or (after a restart) at the language question. One
        // that first appears at a later step began before tracking (e.g. resumed from the /delete screen): its
        // earlier steps are unknown, so it is kept out of the per-step figures like the backfill.
        $source = $firstIndex !== null && $firstIndex > (int) self::index('language') ? 'backfill' : 'tracked';

        // The attempt directly before, if it was restarted or cancelled, is continued by this one.
        $previous = RegistrationJourney::query()->where('user_id', $user->id)->latest('id')->first(['id', 'root_journey_id', 'ended_reason']);
        $continues = in_array($previous?->ended_reason, ['restarted', 'cancelled'], true) ? $previous : null;

        return RegistrationJourney::query()->create(['user_id' => $user->id, 'continues_journey_id' => $continues?->id,
            'root_journey_id' => $continues ? ($continues->root_journey_id ?? $continues->id) : null, 'source' => $source,
            'started_at' => now(), 'last_activity_at' => now()] + $this->facts($user));
    }

    private function closeVisit(RegistrationJourney $journey, string $outcome): void
    {
        RegistrationStepVisit::query()->where('journey_id', $journey->id)->whereNull('left_at')
            ->update(['left_at' => now(), 'outcome' => $outcome]);
    }

    /** @return array{locale: string|null, country_code?: string} */
    private function facts(User $user): array
    {
        $country = $user->profile()->value('country_code');

        return ['locale' => $user->locale] + ($country ? ['country_code' => $country] : []);
    }

    private function safely(callable $work): void
    {
        try {
            $work();
        } catch (QueryException $e) {
            // Two updates of the same member at once may race on the "one open journey" index: harmless.
            if (! str_contains($e->getMessage(), 'registration_journeys_one_open')) {
                report($e);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
