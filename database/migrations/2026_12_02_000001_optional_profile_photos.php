<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Profile photos become optional (a profile without one is shown with the default avatar).
 *
 * - profiles_complete_check no longer requires photos_count >= 1; every other requirement is unchanged.
 *   Existing photos and profiles are not touched.
 * - registration_step_visits.skipped records "Skip" at the photo step, so the registration funnel tells a
 *   skipped photo step apart from a registration abandoned there. Earlier visits stay false.
 *
 * Rollback restores the old rule. It refuses while published profiles without a photo exist: PostgreSQL
 * checks a constraint on every later write of a row (NOT VALID only skips the initial scan), and the older
 * code expects a photo, so those profiles must be dealt with first (the member adds a photo, or the profile
 * is hidden/unpublished by a moderator). No member data is changed by the rollback itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE profiles DROP CONSTRAINT IF EXISTS profiles_complete_check');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_complete_check CHECK (NOT is_complete OR (display_name IS NOT NULL AND (birth_date IS NOT NULL OR age_years IS NOT NULL) AND gender IS NOT NULL AND country_code IS NOT NULL))');

        Schema::table('registration_step_visits', function (Blueprint $table) {
            $table->boolean('skipped')->default(false);
        });
    }

    public function down(): void
    {
        $photoless = DB::table('profiles')->where('is_complete', true)->where('photos_count', '<', 1)->count();
        if ($photoless > 0) {
            throw new RuntimeException("Rollback refused: {$photoless} published profile(s) have no photo. "
                .'The old rule (a published profile needs a photo) would reject every later update of them. '
                .'Resolve them first (photo added, or profile unpublished), then roll back.');
        }

        Schema::table('registration_step_visits', function (Blueprint $table) {
            $table->dropColumn('skipped');
        });

        DB::statement('ALTER TABLE profiles DROP CONSTRAINT IF EXISTS profiles_complete_check');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_complete_check CHECK (NOT is_complete OR (display_name IS NOT NULL AND (birth_date IS NOT NULL OR age_years IS NOT NULL) AND gender IS NOT NULL AND country_code IS NOT NULL AND photos_count >= 1))');
    }
};
