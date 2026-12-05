<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-engagement notifications (additive). One row per notification kind, edited in the admin panel: on/off,
 * its threshold and optional texts per language (empty = the built-in translation). Notifications get the
 * moments a member tapped its button, came back afterwards and, for an unfinished registration, completed it.
 * No member data is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reengagement_campaigns', function (Blueprint $table) {
            $table->string('key', 32)->primary();
            $table->boolean('enabled')->default(true);
            // Days of inactivity, or hours for an unfinished registration; null where there is none (likes).
            $table->unsignedSmallInteger('threshold')->nullable();
            // {"en": "...", "ru": "...", "hy": "..."}: admin overrides; a missing or empty one uses the translation.
            $table->jsonb('texts')->default('{}');
            $table->foreignId('updated_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE reengagement_campaigns ADD CONSTRAINT reengagement_campaigns_key_check CHECK (key IN ('inactive_5','like','new_profiles','registration','inactive_10'))");
        DB::statement('ALTER TABLE reengagement_campaigns ADD CONSTRAINT reengagement_campaigns_threshold_check CHECK (threshold IS NULL OR threshold BETWEEN 1 AND 720)');

        $now = now();
        foreach (['inactive_5' => 5, 'like' => null, 'new_profiles' => 3, 'registration' => 24, 'inactive_10' => 10] as $key => $threshold) {
            DB::table('reengagement_campaigns')->insert(['key' => $key, 'enabled' => true, 'threshold' => $threshold, 'texts' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('clicked_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('converted_at')->nullable();
        });
        // Finding a member's recent messages still waiting for their return (checked on activity).
        // Like notifications sent before this release are not counted as returns afterwards.
        DB::table('notifications')->where('type', 'like_received')->whereNull('returned_at')->update(['returned_at' => now()]);
        DB::statement("CREATE INDEX notifications_awaiting_return ON notifications (user_id, sent_at) WHERE returned_at IS NULL AND status = 'sent' AND type IN ('reengagement','like_received')");
    }

    public function down(): void
    {
        // The older code does not know this notification type (its enum would fail to load these rows).
        DB::table('notifications')->where('type', 'reengagement')->delete();
        DB::statement('DROP INDEX IF EXISTS notifications_awaiting_return');
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn(['clicked_at', 'returned_at', 'converted_at']);
        });
        Schema::dropIfExists('reengagement_campaigns');
    }
};
