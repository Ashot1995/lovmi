<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "My matches" and "Who liked me" become Premium sections (owner decision, 2026-11-29). No match or like
 * is deleted: buying Premium opens the existing history at once, and expiry only hides it again. Match
 * notifications with the other person's Telegram profile stay free for everyone. Both switches remain
 * editable in the admin panel (Monetization → Feature switches).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('feature_flags')->insertOrIgnore(['key' => 'my_matches', 'mode' => 'premium', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('feature_flags')->where('key', 'who_liked_me')->update(['mode' => 'premium', 'updated_at' => now()]);
        Cache::forget('lovmi:feature_flags');
    }

    public function down(): void
    {
        DB::table('feature_flags')->where('key', 'my_matches')->delete();
        DB::table('feature_flags')->where('key', 'who_liked_me')->update(['mode' => 'everyone', 'updated_at' => now()]);
        Cache::forget('lovmi:feature_flags');
    }
};
