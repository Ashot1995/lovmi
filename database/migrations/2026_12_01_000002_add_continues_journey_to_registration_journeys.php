<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links a registration attempt to the restarted or cancelled attempt it continues (continues_journey_id)
 * and to the first attempt of that chain (root_journey_id, NULL on the first attempt itself), recorded when
 * it is created. The funnel counts a person once per chain; the links survive the purge of the account row
 * (which clears user_id), so past figures do not change later. Additive; existing links are derived from
 * stored rows only (same account, the attempt directly before it, ended as restarted or cancelled).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_journeys', function (Blueprint $table) {
            $table->foreignId('continues_journey_id')->nullable()->after('user_id')
                ->constrained('registration_journeys')->nullOnDelete();
            $table->index('continues_journey_id');
            $table->unsignedBigInteger('root_journey_id')->nullable()->after('continues_journey_id')->index();
        });

        DB::statement("
            UPDATE registration_journeys n SET continues_journey_id = p.id
            FROM registration_journeys p
            WHERE n.user_id IS NOT NULL AND p.user_id = n.user_id AND p.id < n.id
              AND p.ended_reason IN ('restarted', 'cancelled')
              AND NOT EXISTS (SELECT 1 FROM registration_journeys m WHERE m.user_id = n.user_id AND m.id > p.id AND m.id < n.id)");

        DB::statement('
            WITH RECURSIVE chain(id, root) AS (
                SELECT id, id FROM registration_journeys WHERE continues_journey_id IS NULL
                UNION ALL
                SELECT n.id, c.root FROM registration_journeys n JOIN chain c ON n.continues_journey_id = c.id
            )
            UPDATE registration_journeys r SET root_journey_id = chain.root
            FROM chain WHERE chain.id = r.id AND chain.root <> r.id');
    }

    public function down(): void
    {
        Schema::table('registration_journeys', function (Blueprint $table) {
            $table->dropColumn('root_journey_id');
            $table->dropConstrainedForeignId('continues_journey_id');
        });
    }
};
