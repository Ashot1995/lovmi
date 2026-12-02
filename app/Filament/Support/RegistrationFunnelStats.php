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
     * Counted per person: the attempts one person chains by restarting or cancelling and beginning again
     * (root_journey_id) count once, by their latest attempt within the filters. Started = reached the first
     * real question (language); completed, ongoing, abandoned and ended split the started people exactly.
     * People who only saw the welcome message are counted separately. Rates use tracked registrations only:
     * abandoned registrations from before tracking were already pruned, so the backfill would overstate them.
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
        $filtered = $this->journeys()->select('j.*')->selectRaw('COALESCE(j.root_journey_id, j.id) AS person');
        $open = 'completed_at IS NULL AND ended_at IS NULL';
        $row = DB::selectOne("
            WITH f AS ({$filtered->toSql()}),
                 s AS (SELECT * FROM f WHERE source = 'backfill' OR furthest_step_index >= 1),
                 p AS (SELECT DISTINCT ON (person) * FROM s ORDER BY person, id DESC),
                 t AS (SELECT * FROM p WHERE source = 'tracked')
            SELECT
                (SELECT COUNT(*) FROM p) AS started,
                (SELECT COUNT(*) FROM p WHERE completed_at IS NOT NULL) AS completed,
                (SELECT COUNT(*) FROM p WHERE {$open} AND last_activity_at >= ?) AS ongoing,
                (SELECT COUNT(*) FROM p WHERE {$open} AND last_activity_at < ?) AS abandoned,
                (SELECT COUNT(*) FROM p WHERE completed_at IS NULL AND ended_at IS NOT NULL) AS ended,
                (SELECT COUNT(DISTINCT person) FROM f WHERE source = 'tracked' AND furthest_step_index = 0
                    AND person NOT IN (SELECT person FROM s)) AS welcome_only,
                (SELECT COUNT(*) FROM s) - (SELECT COUNT(*) FROM p) AS restarts,
                (SELECT COUNT(*) FROM f WHERE source = 'tracked') AS tracked,
                (SELECT COUNT(*) FROM f WHERE source = 'backfill') AS backfilled,
                (SELECT COUNT(*) FROM t) AS t_started,
                (SELECT COUNT(*) FROM t WHERE completed_at IS NOT NULL) AS t_completed,
                (SELECT COUNT(*) FROM t WHERE {$open} AND last_activity_at < ?) AS t_abandoned,
                (SELECT COUNT(*) FROM t WHERE completed_at IS NULL AND ended_at IS NOT NULL) AS t_ended",
            [...$filtered->getBindings(), $cutoff, $cutoff, $cutoff]);
        $ts = (int) $row->t_started;
        $rate = fn (int $n): float => $ts > 0 ? round(100 * $n / $ts, 1) : 0.0;

        return $this->summary = [
            'started' => (int) $row->started, 'completed' => (int) $row->completed, 'ongoing' => (int) $row->ongoing,
            'abandoned' => (int) $row->abandoned, 'ended' => (int) $row->ended, 'welcome_only' => (int) $row->welcome_only,
            'restarts' => (int) $row->restarts, 'tracked' => (int) $row->tracked, 'backfilled' => (int) $row->backfilled,
            'tracked_started' => $ts,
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
     * @return list<array{step: string, index: int, reached: int, completed: int, skipped: int, stopped: int, ongoing: int, abandoned: int, ended: int, dropoff: float, avg_seconds: int|null, median_seconds: int|null}>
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
                COUNT(DISTINCT v.journey_id) FILTER (WHERE j.furthest_step_index > v.step_index OR j.completed_at IS NOT NULL) AS completed,
                COUNT(DISTINCT v.journey_id) FILTER (WHERE v.skipped AND (j.furthest_step_index > v.step_index OR j.completed_at IS NOT NULL)
                    AND NOT EXISTS (SELECT 1 FROM registration_step_visits l WHERE l.journey_id = v.journey_id AND l.step = v.step AND l.id > v.id)) AS skipped')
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
            // Of those who completed the step, how many chose "Skip" on their last visit to it (optional steps:
            // photos; going back and adding a photo after all is not a skip). They moved on: never counted as
            // "did not continue".
            $k = (int) ($counts->get($i)->skipped ?? 0);
            $s = $stuck->get($i);
            $rows[] = [
                'step' => $step, 'index' => $i, 'reached' => $r, 'completed' => $c, 'skipped' => $k, 'stopped' => $r - $c,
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
