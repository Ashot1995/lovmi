<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('liker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('liked_id')->constrained('users')->cascadeOnDelete();
            // The allowance day this like was counted against.
            $table->date('usage_date');
            // Set when the recipient skips the like in "Who liked me".
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('created_at');

            $table->unique(['liker_id', 'liked_id']);
            $table->index(['liked_id', 'created_at']);
            $table->index('created_at');
        });
        DB::statement('ALTER TABLE likes ADD CONSTRAINT likes_not_self_check CHECK (liker_id <> liked_id)');

        Schema::create('profile_skips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('skipper_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('skipped_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('times')->default(1);
            $table->timestamp('skipped_at');

            $table->unique(['skipper_id', 'skipped_id']);
            $table->index('skipped_id');
        });
        DB::statement('ALTER TABLE profile_skips ADD CONSTRAINT profile_skips_not_self_check CHECK (skipper_id <> skipped_id)');

        // Authoritative daily like counter. One row per identity per calendar day.
        // Keyed by identity hash (not user id) so recreating a profile cannot reset it.
        Schema::create('daily_like_usage', function (Blueprint $table) {
            $table->id();
            $table->char('identity_hash', 64);
            $table->date('usage_date');
            $table->unsignedSmallInteger('used')->default(0);
            // Limit in force when the row was created; the CHECK below makes over-use impossible.
            $table->unsignedSmallInteger('quota');
            $table->timestamps();

            $table->unique(['identity_hash', 'usage_date']);
            $table->index('usage_date');
        });
        DB::statement('ALTER TABLE daily_like_usage ADD CONSTRAINT daily_like_usage_bounds_check CHECK (used >= 0 AND used <= quota AND quota BETWEEN 1 AND 20)');

        Schema::create('matches', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 16)->unique();
            // Canonical pair: the smaller user id always goes in user_low_id.
            $table->foreignId('user_low_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_high_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 8)->default('active');
            $table->foreignId('ended_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ended_reason', 16)->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->unique(['user_low_id', 'user_high_id']);
            $table->index(['user_high_id', 'status']);
            $table->index(['user_low_id', 'status']);
        });
        DB::statement('ALTER TABLE matches ADD CONSTRAINT matches_canonical_pair_check CHECK (user_low_id < user_high_id)');
        DB::statement("ALTER TABLE matches ADD CONSTRAINT matches_status_check CHECK (status IN ('active','ended'))");

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->unique()->constrained('matches')->cascadeOnDelete();
            $table->string('status', 8)->default('open');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE conversations ADD CONSTRAINT conversations_status_check CHECK (status IN ('open','closed'))");

        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            // Encrypted at rest (Laravel "encrypted" cast). Pruned after the retention window.
            $table->text('body');
            $table->timestamp('created_at');

            $table->index(['conversation_id', 'id']);
            $table->index('sender_id');
            $table->index('created_at');
        });

        // Explicit consent record for revealing a Telegram @username to a match.
        Schema::create('contact_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('shared_at');
            $table->unique(['match_id', 'user_id']);
        });

        Schema::create('blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at');

            $table->unique(['blocker_id', 'blocked_id']);
            $table->index('blocked_id');
        });
        DB::statement('ALTER TABLE blocks ADD CONSTRAINT blocks_not_self_check CHECK (blocker_id <> blocked_id)');
    }

    public function down(): void
    {
        foreach (['blocks', 'contact_shares', 'conversation_messages', 'conversations', 'matches', 'daily_like_usage', 'profile_skips', 'likes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
