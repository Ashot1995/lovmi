<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links a registration attempt to the restarted or cancelled attempt it continues, recorded when it is
 * created. The funnel counts such a person once; the link survives the purge of the account row (which
 * clears user_id), so past figures do not change later. Additive; existing links are derived from stored
 * rows only (same account, the attempt directly before it, ended as restarted or cancelled).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_journeys', function (Blueprint $table) {
            $table->foreignId('continues_journey_id')->nullable()->after('user_id')
                ->constrained('registration_journeys')->nullOnDelete();
            $table->index('continues_journey_id');
        });

        DB::statement("
            UPDATE registration_journeys n SET continues_journey_id = p.id
            FROM registration_journeys p
            WHERE n.user_id IS NOT NULL AND p.user_id = n.user_id AND p.id < n.id
              AND p.ended_reason IN ('restarted', 'cancelled')
              AND NOT EXISTS (SELECT 1 FROM registration_journeys m WHERE m.user_id = n.user_id AND m.id > p.id AND m.id < n.id)");
    }

    public function down(): void
    {
        Schema::table('registration_journeys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('continues_journey_id');
        });
    }
};
