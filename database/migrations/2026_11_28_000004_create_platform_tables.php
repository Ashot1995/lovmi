<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            // One attribution per referred account, ever.
            $table->foreignId('referred_user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestamp('link_used_at');
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('profile_completed_at')->nullable();
            $table->timestamp('activated_at')->nullable();

            $table->index(['referrer_id', 'link_used_at']);
        });
        DB::statement('ALTER TABLE referrals ADD CONSTRAINT referrals_not_self_check CHECK (referrer_id <> referred_user_id)');

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 24);
            // Makes delivery idempotent: one row per logical event per recipient.
            $table->string('dedupe_key', 120)->unique();
            $table->jsonb('payload')->default('{}');
            $table->string('status', 10)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 200)->nullable();
            // Exclusive claim by one worker; a stale claim (crashed worker) can be taken over.
            $table->timestamp('claimed_at')->nullable();
            // Set while a job waits in backoff, so the sweeper does not enqueue a second copy.
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_status_check CHECK (status IN ('pending','sending','sent','skipped','failed'))");

        // Update ledger. The primary key is Telegram's update_id, which is what deduplicates.
        Schema::create('telegram_updates', function (Blueprint $table) {
            $table->bigInteger('update_id')->primary();
            $table->string('type', 24);
            $table->string('status', 12)->default('received');
            // Encrypted, only present while a webhook update waits for the queue; cleared afterwards.
            $table->text('payload')->nullable();
            $table->string('error', 200)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();

            $table->index(['status', 'received_at']);
            $table->index('received_at');
        });
        DB::statement("ALTER TABLE telegram_updates ADD CONSTRAINT telegram_updates_status_check CHECK (status IN ('received','processing','processed','ignored','failed'))");

        Schema::create('account_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('identity_hash', 64)->nullable()->index();
            $table->string('status', 10)->default('completed');
            $table->timestamp('requested_at');
            $table->timestamp('completed_at')->nullable();
            // When the retained pseudonymous hash must be erased.
            $table->timestamp('purge_after')->nullable();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key', 80)->primary();
            $table->jsonb('value');
            $table->foreignId('updated_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        // Privacy-preserving analytics: daily aggregate counters only, no user ids.
        Schema::create('metric_counters', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('metric', 60);
            $table->unsignedBigInteger('value')->default(0);
            $table->unique(['day', 'metric']);
        });
    }

    public function down(): void
    {
        foreach (['metric_counters', 'app_settings', 'account_deletion_requests', 'telegram_updates', 'notifications', 'referrals'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
