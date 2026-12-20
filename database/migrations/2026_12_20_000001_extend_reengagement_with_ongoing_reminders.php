<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ongoing re-engagement reminders: three more kinds (one per reason to come back), sent in turn for as long
 * as a member stays away. Additive: the existing kinds and their rows are untouched.
 */
return new class extends Migration
{
    private const KINDS = ['ongoing_likes', 'ongoing_new_profiles', 'ongoing_discover'];

    public function up(): void
    {
        DB::statement('ALTER TABLE reengagement_campaigns DROP CONSTRAINT reengagement_campaigns_key_check');
        DB::statement("ALTER TABLE reengagement_campaigns ADD CONSTRAINT reengagement_campaigns_key_check CHECK (key IN ('inactive_5','like','new_profiles','registration','inactive_10','ongoing_likes','ongoing_new_profiles','ongoing_discover'))");

        $now = now();
        foreach (self::KINDS as $key) {
            DB::table('reengagement_campaigns')->insertOrIgnore(['key' => $key, 'enabled' => true, 'threshold' => null, 'texts' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // The older code would show these kinds' queued messages with the first inactivity text.
        DB::table('notifications')->where('type', 'reengagement')->whereIn(DB::raw("payload->>'kind'"), self::KINDS)->delete();
        DB::table('reengagement_campaigns')->whereIn('key', self::KINDS)->delete();
        DB::table('app_settings')->whereIn('key', ['reengagement.ongoing_start_days', 'reengagement.ongoing_repeat_days'])->delete();
        DB::statement('ALTER TABLE reengagement_campaigns DROP CONSTRAINT reengagement_campaigns_key_check');
        DB::statement("ALTER TABLE reengagement_campaigns ADD CONSTRAINT reengagement_campaigns_key_check CHECK (key IN ('inactive_5','like','new_profiles','registration','inactive_10'))");
    }
};
