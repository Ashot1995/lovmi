<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registration funnel tracking.
 *
 * - registration_journeys: one row per registration attempt. Only what the funnel needs: language, country
 *   (once known), timestamps, the current and furthest step. No names, no answers, no Telegram data.
 *   user_id is nulled when the account row is finally purged (deleted and pruned accounts stay as anonymous
 *   rows for the retention period first); the journey keeps the statistics.
 * - registration_step_visits: one row each time a step's question is shown (presented_at), closed when the
 *   member moves on (left_at, outcome). Re-sending the same question (e.g. after an invalid answer) does
 *   not create a new visit.
 *
 * History: only what existing data proves is backfilled (source 'backfill'): completed registrations (start
 * = account creation, completion = registered_at) and unfinished ones with their current step from the
 * conversation state. Earlier steps and step times of the past are unknown and are NOT invented.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_journeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 10)->default('tracked');
            $table->string('locale', 5)->nullable();
            $table->char('country_code', 2)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('last_activity_at');
            $table->string('current_step', 20)->nullable();
            $table->timestamp('current_step_presented_at')->nullable();
            $table->unsignedSmallInteger('furthest_step_index')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('ended_reason', 20)->nullable();
            $table->timestamps();
            $table->index('started_at');
            $table->index(['completed_at', 'ended_at', 'last_activity_at']);
        });
        DB::statement("ALTER TABLE registration_journeys ADD CONSTRAINT registration_journeys_source_check CHECK (source IN ('tracked','backfill'))");
        DB::statement("ALTER TABLE registration_journeys ADD CONSTRAINT registration_journeys_reason_check CHECK (ended_reason IS NULL OR ended_reason IN ('cancelled','restarted','underage','deleted'))");
        // At most one open journey per account.
        DB::statement('CREATE UNIQUE INDEX registration_journeys_one_open ON registration_journeys (user_id) WHERE completed_at IS NULL AND ended_at IS NULL AND user_id IS NOT NULL');

        Schema::create('registration_step_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journey_id')->constrained('registration_journeys')->cascadeOnDelete();
            $table->string('step', 20);
            $table->unsignedSmallInteger('step_index');
            $table->timestamp('presented_at');
            $table->timestamp('left_at')->nullable();
            $table->string('outcome', 10)->nullable();
            $table->index('journey_id');
            $table->index(['step', 'presented_at']);
        });
        DB::statement("ALTER TABLE registration_step_visits ADD CONSTRAINT registration_step_visits_outcome_check CHECK (outcome IS NULL OR outcome IN ('advanced','back','completed','ended'))");

        $this->backfill();
    }

    /** Only facts already stored: no step history and no step durations are invented. */
    private function backfill(): void
    {
        $now = now();
        // Completed registrations (the account may since have been hidden, suspended, banned or deleted).
        DB::statement("
            INSERT INTO registration_journeys (user_id, source, locale, country_code, started_at, last_activity_at, completed_at, created_at, updated_at)
            SELECT u.id, 'backfill', u.locale, p.country_code, COALESCE(u.created_at, u.registered_at), u.registered_at, u.registered_at, ?, ?
            FROM users u LEFT JOIN profiles p ON p.user_id = u.id
            WHERE u.registered_at IS NOT NULL", [$now, $now]);

        // Unfinished registrations whose conversation state proves they started: the current step is known.
        DB::statement("
            INSERT INTO registration_journeys (user_id, source, locale, country_code, started_at, last_activity_at, current_step, created_at, updated_at)
            SELECT u.id, 'backfill', u.locale, p.country_code, COALESCE(u.created_at, cs.created_at, ?),
                   GREATEST(COALESCE(u.created_at, cs.created_at, ?), COALESCE(cs.updated_at, u.last_active_at, u.created_at, ?)),
                   cs.step, ?, ?
            FROM users u
            LEFT JOIN profiles p ON p.user_id = u.id
            LEFT JOIN conversation_states cs ON cs.user_id = u.id
            WHERE u.status = 'registering' AND u.registered_at IS NULL AND u.underage_locked_at IS NULL
              AND cs.flow = 'registration'", [$now, $now, $now, $now, $now]);
        // Accounts that only saw the welcome message (no registration state) are not counted as started:
        // whether they were shown it, and when, is not recorded anywhere.
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_step_visits');
        Schema::dropIfExists('registration_journeys');
    }
};
