<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->char('country_code', 2);
            $table->string('name_en', 80);
            $table->string('name_hy', 80);
            $table->string('name_ru', 80);
            $table->decimal('latitude', 5, 2);
            $table->decimal('longitude', 6, 2);
            $table->unsignedInteger('population')->default(0);
            $table->unique(['country_code', 'name_en']);
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            // Opaque identifier used in callbacks and exports instead of the primary key.
            $table->string('public_id', 16)->unique();
            // Telegram ids have up to 52 significant bits. Null after account deletion.
            $table->bigInteger('telegram_id')->nullable();
            // HMAC of the Telegram id. Survives deletion so limits and bans cannot be reset.
            $table->char('identity_hash', 64)->nullable()->index();
            $table->string('telegram_username', 64)->nullable();
            $table->string('telegram_language_code', 16)->nullable();
            $table->char('locale', 2)->nullable();
            $table->string('status', 16)->default('registering');
            $table->timestamp('suspended_until')->nullable();
            // Status to return to when a suspension or ban is lifted (e.g. 'hidden').
            $table->string('restore_status', 16)->nullable();
            $table->timestamp('underage_locked_at')->nullable();
            $table->string('referral_code', 12)->unique();
            $table->unsignedInteger('referral_link_uses')->default(0);
            $table->unsignedSmallInteger('warnings_count')->default(0);
            $table->timestamp('bot_blocked_at')->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_active_at']);
            $table->index('created_at');
        });
        // Partial unique index (not a constraint): PostgreSQL does not treat it as a foreign-key "key",
        // so clearing telegram_id on deletion keeps a FOR NO KEY UPDATE lock and cannot deadlock with
        // other members' FK inserts (blocks, reports, likes) that hold KEY SHARE on the row.
        DB::statement('CREATE UNIQUE INDEX users_telegram_id_unique ON users (telegram_id) WHERE telegram_id IS NOT NULL');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ('registering','active','hidden','suspended','banned','deleted'))");
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_locale_check CHECK (locale IS NULL OR locale IN ('hy','ru','en'))");

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('display_name', 40)->nullable();
            $table->date('birth_date')->nullable();
            $table->string('gender', 12)->nullable();
            $table->text('bio')->nullable();
            $table->char('country_code', 2)->nullable();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->string('city_name', 80)->nullable();
            // Normalised city identifier used for same-city matching when there are no coordinates.
            $table->string('city_key', 100)->nullable();
            // Rounded to ~1 km before storage. Never shown to other members.
            $table->decimal('latitude', 5, 2)->nullable();
            $table->decimal('longitude', 6, 2)->nullable();
            $table->string('location_source', 8)->nullable();
            $table->unsignedSmallInteger('photos_count')->default(0);
            $table->boolean('is_complete')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->string('moderation_status', 16)->default('pending');
            $table->string('moderation_note', 500)->nullable();
            // When the profile entered the review queue (impressions must not reorder the queue).
            $table->timestamp('review_requested_at')->nullable();
            // Set only by a real verification process. None exists in this release.
            $table->timestamp('verified_at')->nullable();
            $table->unsignedInteger('impressions_count')->default(0);
            $table->timestamp('last_shown_at')->nullable();
            $table->timestamps();

            $table->index(['country_code', 'gender', 'birth_date']);
            $table->index(['latitude', 'longitude']);
            $table->index(['country_code', 'city_key']);
            $table->index(['moderation_status', 'review_requested_at']);
        });
        DB::statement("ALTER TABLE profiles ADD CONSTRAINT profiles_gender_check CHECK (gender IS NULL OR gender IN ('man','woman','non_binary'))");
        DB::statement("ALTER TABLE profiles ADD CONSTRAINT profiles_moderation_check CHECK (moderation_status IN ('pending','approved','rejected','held','resubmitted'))");
        DB::statement("ALTER TABLE profiles ADD CONSTRAINT profiles_location_source_check CHECK (location_source IS NULL OR location_source IN ('shared','manual'))");
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_latitude_check CHECK (latitude IS NULL OR (latitude BETWEEN -90 AND 90))');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_longitude_check CHECK (longitude IS NULL OR (longitude BETWEEN -180 AND 180))');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_bio_length_check CHECK (bio IS NULL OR char_length(bio) <= 500)');
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_photos_count_check CHECK (photos_count BETWEEN 0 AND 6)');
        // Last line of defence for the 18+ rule: a published profile's owner was 18 on the day of publication.
        DB::statement("ALTER TABLE profiles ADD CONSTRAINT profiles_adult_check CHECK (published_at IS NULL OR birth_date IS NULL OR birth_date <= (published_at::date - INTERVAL '18 years'))");
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_complete_check CHECK (NOT is_complete OR (display_name IS NOT NULL AND birth_date IS NOT NULL AND gender IS NOT NULL AND country_code IS NOT NULL AND photos_count >= 1))');

        Schema::create('profile_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->text('telegram_file_id');
            $table->string('telegram_file_unique_id', 64);
            $table->unsignedSmallInteger('position')->default(0);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->timestamps();

            $table->unique(['profile_id', 'telegram_file_unique_id']);
            $table->index(['profile_id', 'position']);
        });
        DB::statement('ALTER TABLE profile_photos ADD CONSTRAINT profile_photos_position_check CHECK (position BETWEEN 0 AND 5)');

        Schema::create('user_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('interested_in', 10)->nullable();
            $table->unsignedSmallInteger('min_age')->default(18);
            $table->unsignedSmallInteger('max_age')->default(99);
            // Null means "anywhere in my country".
            $table->unsignedSmallInteger('max_distance_km')->nullable();
            $table->boolean('show_distance')->default(true);
            $table->timestamps();
        });
        DB::statement("ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_interest_check CHECK (interested_in IS NULL OR interested_in IN ('men','women','everyone'))");
        DB::statement('ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_age_check CHECK (min_age >= 18 AND max_age <= 99 AND min_age <= max_age)');
        DB::statement('ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_distance_check CHECK (max_distance_km IS NULL OR max_distance_km BETWEEN 1 AND 20000)');

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('matches')->default(true);
            $table->boolean('likes')->default(true);
            $table->boolean('messages')->default(true);
            $table->boolean('reminders')->default(true);
            $table->unsignedSmallInteger('quiet_start')->nullable();
            $table->unsignedSmallInteger('quiet_end')->nullable();
            $table->string('timezone', 40)->default('Asia/Yerevan');
            $table->timestamps();
        });
        DB::statement('ALTER TABLE notification_preferences ADD CONSTRAINT notification_preferences_quiet_check CHECK ((quiet_start IS NULL AND quiet_end IS NULL) OR (quiet_start BETWEEN 0 AND 23 AND quiet_end BETWEEN 0 AND 23 AND quiet_start <> quiet_end))');

        // Durable bot conversation state: registration, edits, chat mode, reports.
        Schema::create('conversation_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('flow', 32);
            $table->string('step', 32);
            $table->jsonb('data')->default('{}');
            $table->timestamps();
        });

        Schema::create('legal_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('document', 20);
            $table->string('version', 20);
            $table->timestamp('accepted_at');
            $table->unique(['user_id', 'document', 'version']);
        });
        DB::statement("ALTER TABLE legal_consents ADD CONSTRAINT legal_consents_document_check CHECK (document IN ('terms','privacy','age_18'))");
    }

    public function down(): void
    {
        foreach (['legal_consents', 'conversation_states', 'notification_preferences', 'user_preferences', 'profile_photos', 'profiles', 'users', 'cities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
