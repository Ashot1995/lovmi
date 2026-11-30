<?php

namespace App\Filament\Support;

use App\Services\RegistrationTracker;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Numbers for the admin "Registration funnel". Per-step figures use only tracked journeys (source
 * 'tracked'): step history from before tracking started does not exist and is never estimated.
 */
class RegistrationFunnelStats
{
    public const STATUSES = ['ongoing' => 'Ongoing', 'abandoned' => 'Abandoned', 'completed' => 'Completed', 'ended' => 'Ended (cancelled, restarted, under 18, deleted)'];

    /** @param  array{from?: string|null, until?: string|null, locale?: string|null, country?: string|null, status?: string|null}  $filters */
    public function __construct(private readonly array $filters = []) {}

    /** @var array<string, int|float>|null computed once per instance */
    private ?array $summary = null;

    /** Never longer than the prune window: a pruned registration must not look "ongoing". */
    public static function abandonAfterHours(): int
    {
        return min(app(Settings::class)->int('registration.abandon_after_hours'),
            max(1, (int) config('lovmi.retention.abandoned_registration_days') * 24));
    }

    /** A Y-m-d filter date, or null when it is empty or malformed (crafted Livewire state must not cause a 500). */
    public static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        return $date !== null && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** Journeys matching the filters (status included), as a query on registration_journeys AS j. */
    public function journeys(bool $withStatus = true): Builder
    {
        $f = $this->filters;
        $q = DB::table('registration_journeys as j');
        self::whereFilters($q, $f, 'j');
        if ($withStatus && filled($f['status'] ?? null)) {
            self::whereStatus($q, (string) $f['status']);
        }

        return $q;
    }

    /**
     * Date (start), language and country filters, shared by the aggregates and the list.
     *
     * @param  array<string, mixed>  $f
     */
    public static function whereFilters(Builder|EloquentBuilder $q, array $f, string $alias): void
    {
        if ($from = self::date($f['from'] ?? null)) {
            $q->where("{$alias}.started_at", '>=', $from->startOfDay());
        }
        if ($until = self::date($f['until'] ?? null)) {
            $q->where("{$alias}.started_at", '<=', $until->endOfDay());
        }
        if (is_string($f['locale'] ?? null) && $f['locale'] !== '') {
            $q->where("{$alias}.locale", $f['locale']);
        }
        if (is_string($f['country'] ?? null) && $f['country'] !== '') {
            $q->where("{$alias}.country_code", $f['country']);
        }
    }

    public static function whereStatus(Builder|EloquentBuilder $q, string $status, string $alias = 'j'): void
    {
        $cutoff = now()->subHours(self::abandonAfterHours());
        match ($status) {
            'completed' => $q->whereNotNull("{$alias}.completed_at"),
            'ended' => $q->whereNull("{$alias}.completed_at")->whereNotNull("{$alias}.ended_at"),
            'abandoned' => $q->whereNull("{$alias}.completed_at")->whereNull("{$alias}.ended_at")->where("{$alias}.last_activity_at", '<', $cutoff),
            'ongoing' => $q->whereNull("{$alias}.completed_at")->whereNull("{$alias}.ended_at")->where("{$alias}.last_activity_at", '>=', $cutoff),
            default => null,
        };
    }

    /**
     * Started = reached the first real question (language). Completed, ongoing, abandoned and ended split
     * the started registrations exactly; people who only saw the welcome message are counted separately.
     * Rates use tracked registrations only: abandoned registrations from before tracking were already
     * pruned, so including the backfill would overstate completion.
     *
     * @return array{started: int, completed: int, ongoing: int, abandoned: int, ended: int, welcome_only: int, restarts: int, tracked: int, backfilled: int,
     *     tracked_started: int, completion_rate: float, abandonment_rate: float, ended_rate: float}
     */
    public function summary(): array
    {
        if ($this->summary !== null) {
            return $this->summary;
        }
        $cutoff = now()->subHours(self::abandonAfterHours());
        // A restarted or cancelled attempt that the same person continued (a later attempt linked to it when
        // it was created, that reached the language question and matches the same filters) is counted once,
        // as that later attempt. The link does not depend on user_id, so purged accounts do not change past figures.
        $later = DB::table('registration_journeys as n')->selectRaw('1')->whereColumn('n.continues_journey_id', 'j.id')
            ->where('n.furthest_step_index', '>=', 1);
        self::whereFilters($later, $this->filters, 'n');
        $rows = $this->journeys()->select('j.*')->selectRaw("(j.ended_reason IN ('restarted', 'cancelled')
            AND EXISTS ({$later->toSql()})) IS TRUE AS superseded", $later->getBindings());
        $notRestart = 'NOT j.superseded';
        $started = "(j.source = 'backfill' OR j.furthest_step_index >= 1) AND {$notRestart}";
        $tracked = "j.source = 'tracked' AND j.furthest_step_index >= 1 AND {$notRestart}";
        $open = 'j.completed_at IS NULL AND j.ended_at IS NULL';
        $row = DB::query()->fromSub($rows, 'j')->selectRaw("
            COUNT(*) FILTER (WHERE {$started}) AS started,
            COUNT(*) FILTER (WHERE {$started} AND j.completed_at IS NOT NULL) AS completed,
            COUNT(*) FILTER (WHERE {$started} AND {$open} AND j.last_activity_at >= ?) AS ongoing,
            COUNT(*) FILTER (WHERE {$started} AND {$open} AND j.last_activity_at < ?) AS abandoned,
            COUNT(*) FILTER (WHERE {$started} AND j.completed_at IS NULL AND j.ended_at IS NOT NULL) AS ended,
            COUNT(*) FILTER (WHERE j.source = 'tracked' AND j.furthest_step_index = 0 AND {$notRestart}) AS welcome_only,
            COUNT(*) FILTER (WHERE j.source = 'tracked') AS tracked,
            COUNT(*) FILTER (WHERE NOT ({$notRestart})) AS restarts,
            COUNT(*) FILTER (WHERE j.source = 'backfill') AS backfilled,
            COUNT(*) FILTER (WHERE {$tracked}) AS t_started,
            COUNT(*) FILTER (WHERE {$tracked} AND j.completed_at IS NOT NULL) AS t_completed,
            COUNT(*) FILTER (WHERE {$tracked} AND {$open} AND j.last_activity_at < ?) AS t_abandoned,
            COUNT(*) FILTER (WHERE {$tracked} AND j.completed_at IS NULL AND j.ended_at IS NOT NULL) AS t_ended", [$cutoff, $cutoff, $cutoff])->first();
        $ts = (int) $row->t_started;
        $rate = fn (int $n): float => $ts > 0 ? round(100 * $n / $ts, 1) : 0.0;

        return $this->summary = [
            'started' => (int) $row->started, 'completed' => (int) $row->completed, 'ongoing' => (int) $row->ongoing,
            'abandoned' => (int) $row->abandoned, 'ended' => (int) $row->ended, 'welcome_only' => (int) $row->welcome_only, 'restarts' => (int) $row->restarts,
            'tracked' => (int) $row->tracked, 'backfilled' => (int) $row->backfilled, 'tracked_started' => $ts,
            'completion_rate' => $rate((int) $row->t_completed),
            'abandonment_rate' => $rate((int) $row->t_abandoned),
            'ended_rate' => $rate((int) $row->t_ended),
        ];
    }

    /**
     * Per step (tracked journeys only): reached (question shown), completed (of those who reached it: moved
     * past it or finished), did not continue (= reached − completed, split into ongoing / abandoned / ended),
     * drop-off %, average and median time from showing the question to moving on.
     *
     * @return list<array{step: string, index: int, reached: int, completed: int, stopped: int, ongoing: int, abandoned: int, ended: int, dropoff: float, avg_seconds: int|null, median_seconds: int|null}>
     */
    public function steps(): array
    {
        $cutoff = now()->subHours(self::abandonAfterHours());
        $journeys = $this->journeys()->where('j.source', 'tracked')->select('j.id');

        // Reached and completed are both counted from the journeys that were shown the step, so a restart
        // (which skips the welcome message) never counts as completing a step it did not see.
        $counts = DB::table('registration_step_visits as v')->join('registration_journeys as j', 'j.id', '=', 'v.journey_id')
            ->whereIn('v.journey_id', $journeys)->groupBy('v.step_index')
            ->selectRaw('v.step_index, COUNT(DISTINCT v.journey_id) AS reached,
                COUNT(DISTINCT v.journey_id) FILTER (WHERE j.furthest_step_index > v.step_index OR j.completed_at IS NOT NULL) AS completed')
            ->get()->keyBy('step_index');
        // Where a registration stopped = the furthest step it reached (going back does not move it).
        $stuck = DB::table('registration_journeys as j')->whereIn('j.id', $journeys)->whereNull('j.completed_at')
            ->groupBy('j.furthest_step_index')->selectRaw('j.furthest_step_index,
                COUNT(*) FILTER (WHERE j.ended_at IS NULL AND j.last_activity_at >= ?) AS ongoing,
                COUNT(*) FILTER (WHERE j.ended_at IS NULL AND j.last_activity_at < ?) AS abandoned,
                COUNT(*) FILTER (WHERE j.ended_at IS NOT NULL) AS ended', [$cutoff, $cutoff])->get()->keyBy('furthest_step_index');
        // Time at a step: the journey's first visit to it only, and only if the member moved on from there
        // (going back, revisits and edits from the preview are left out). Ordered by id: timestamps have whole
        // seconds. Never estimated.
        $times = DB::table('registration_step_visits as v')->whereIn('v.journey_id', $journeys)
            ->whereIn('v.outcome', ['advanced', 'completed'])
            ->whereNotExists(fn (Builder $q) => $q->from('registration_step_visits as e')->whereColumn('e.journey_id', 'v.journey_id')
                ->whereColumn('e.step_index', '>=', 'v.step_index')->whereColumn('e.id', '<', 'v.id'))
            ->groupBy('v.step_index')
            ->selectRaw('v.step_index, AVG(EXTRACT(EPOCH FROM (v.left_at - v.presented_at))) AS avg_s,
                percentile_cont(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (v.left_at - v.presented_at))) AS median_s')
            ->get()->keyBy('step_index');

        $rows = [];
        foreach (RegistrationTracker::steps() as $i => $step) {
            $r = (int) ($counts->get($i)->reached ?? 0);
            $c = (int) ($counts->get($i)->completed ?? 0);
            $s = $stuck->get($i);
            $rows[] = [
                'step' => $step, 'index' => $i, 'reached' => $r, 'completed' => $c, 'stopped' => $r - $c,
                'ongoing' => (int) ($s->ongoing ?? 0), 'abandoned' => (int) ($s->abandoned ?? 0), 'ended' => (int) ($s->ended ?? 0),
                'dropoff' => $r > 0 ? round(100 * ($r - $c) / $r, 1) : 0.0,
                'avg_seconds' => isset($times[$i]) ? (int) round((float) $times[$i]->avg_s) : null,
                'median_seconds' => isset($times[$i]) ? (int) round((float) $times[$i]->median_s) : null,
            ];
        }

        return $rows;
    }

    /** @return array<string, string> */
    public static function localeOptions(): array
    {
        return DB::table('registration_journeys')->whereNotNull('locale')->distinct()->orderBy('locale')->pluck('locale', 'locale')->all();
    }

    /** @return array<string, string> */
    public static function countryOptions(): array
    {
        return DB::table('registration_journeys')->whereNotNull('country_code')->distinct()->orderBy('country_code')->pluck('country_code', 'country_code')->all();
    }
}
