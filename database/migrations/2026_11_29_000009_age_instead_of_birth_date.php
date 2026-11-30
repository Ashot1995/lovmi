<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registration asks for the age (a number) instead of the date of birth.
 *
 * - New profiles store the age as entered (`age_years`) and the day it was entered (`age_set_on`);
 *   the current age is age_years + full years since age_set_on. No birth date is ever invented.
 * - Existing profiles keep their real `birth_date`, which stays authoritative for them until the member
 *   changes their age (then birth_date is cleared and the entered age is used).
 * - A complete profile needs either a birth date or an entered age; the adult rule applies to both.
 * - Registration states waiting at the old "birth_date" step continue at the new "age" step.
 * - The oldest accepted age is now 100 (preferences may go up to 100).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedSmallInteger('age_years')->nullable();
            $table->date('age_set_on')->nullable();
        });
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_age_years_check CHECK (age_years IS NULL OR (age_years BETWEEN 18 AND 100 AND age_set_on IS NOT NULL))');
        DB::statement('ALTER TABLE profiles DROP CONSTRAINT profiles_complete_check');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_complete_check CHECK (NOT is_complete OR (display_name IS NOT NULL AND (birth_date IS NOT NULL OR age_years IS NOT NULL) AND gender IS NOT NULL AND country_code IS NOT NULL AND photos_count >= 1))');

        DB::statement('ALTER TABLE user_preferences DROP CONSTRAINT user_preferences_age_check');
        DB::statement('ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_age_check CHECK (min_age >= 18 AND max_age <= 100 AND min_age <= max_age)');

        DB::table('conversation_states')->whereIn('flow', ['registration', 'edit'])->where('step', 'birth_date')->update(['step' => 'age']);
    }

    public function down(): void
    {
        // Profiles that only have an entered age cannot satisfy the old constraint, and inventing birth
        // dates for them is not allowed: the rollback refuses instead (restore from a backup if needed).
        if (DB::table('profiles')->whereNull('birth_date')->whereNotNull('age_years')->exists()) {
            throw new RuntimeException('Profiles registered with an age (no birth date) exist; this migration cannot be rolled back safely.');
        }
        DB::table('conversation_states')->whereIn('flow', ['registration', 'edit'])->where('step', 'age')->update(['step' => 'birth_date']);
        DB::table('user_preferences')->where('max_age', '>', 99)->update(['max_age' => 99]);
        DB::table('user_preferences')->where('min_age', '>', 99)->update(['min_age' => 99]);
        DB::statement('ALTER TABLE user_preferences DROP CONSTRAINT user_preferences_age_check');
        DB::statement('ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_age_check CHECK (min_age >= 18 AND max_age <= 99 AND min_age <= max_age)');
        DB::statement('ALTER TABLE profiles DROP CONSTRAINT profiles_complete_check');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_complete_check CHECK (NOT is_complete OR display_name IS NOT NULL AND birth_date IS NOT NULL AND gender IS NOT NULL AND country_code IS NOT NULL AND photos_count >= 1)');
        DB::statement('ALTER TABLE profiles DROP CONSTRAINT profiles_age_years_check');
        Schema::table('profiles', fn (Blueprint $table) => $table->dropColumn(['age_years', 'age_set_on']));
    }
};
