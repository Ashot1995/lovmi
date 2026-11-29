<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('email')->unique();
            $table->string('password');
            // Filament app (TOTP) authentication. Both encrypted by model casts.
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->string('label', 80);
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique();
            $table->string('label', 120);
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('admin_user_role', function (Blueprint $table) {
            $table->foreignId('admin_user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['admin_user_id', 'role_id']);
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 16)->unique();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            // Null for a general safety report made with /report.
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 24);
            $table->text('description')->nullable();
            $table->string('context', 16)->default('general');
            $table->unsignedSmallInteger('priority')->default(10);
            $table->string('status', 12)->default('pending');
            $table->foreignId('assigned_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->foreignId('resolved_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'priority', 'created_at']);
            $table->index('reported_user_id');
            $table->index('reporter_id');
        });
        DB::statement("ALTER TABLE reports ADD CONSTRAINT reports_category_check CHECK (category IN ('underage','fake','harassment','scam','spam','inappropriate','impersonation','threat','other'))");
        DB::statement("ALTER TABLE reports ADD CONSTRAINT reports_status_check CHECK (status IN ('pending','in_review','resolved','dismissed'))");
        DB::statement('ALTER TABLE reports ADD CONSTRAINT reports_description_check CHECK (description IS NULL OR char_length(description) <= 1000)');
        // One open report per reporter and target: repeated taps cannot flood the queue.
        DB::statement("CREATE UNIQUE INDEX reports_one_open_per_pair ON reports (reporter_id, reported_user_id) WHERE status IN ('pending','in_review') AND reported_user_id IS NOT NULL");

        Schema::create('moderation_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('report_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 20);
            $table->text('reason')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at');

            $table->index(['user_id', 'created_at']);
        });
        DB::statement("ALTER TABLE moderation_actions ADD CONSTRAINT moderation_actions_action_check CHECK (action IN ('warning','suspend','ban','restore','profile_approve','profile_reject','photo_remove','auto_hide','note'))");

        Schema::create('appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('message');
            $table->string('status', 10)->default('pending');
            $table->foreignId('reviewed_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('decision_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE appeals ADD CONSTRAINT appeals_status_check CHECK (status IN ('pending','accepted','rejected'))");
        DB::statement("CREATE UNIQUE INDEX appeals_one_pending_per_user ON appeals (user_id) WHERE status = 'pending'");

        // A ban follows the Telegram identity so deleting the account does not lift it.
        Schema::create('banned_identities', function (Blueprint $table) {
            $table->id();
            $table->char('identity_hash', 64)->unique();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 60);
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            // Never contains message bodies, tokens or profile text.
            $table->jsonb('metadata')->default('{}');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at');

            $table->index(['subject_type', 'subject_id']);
            $table->index(['admin_user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'banned_identities', 'appeals', 'moderation_actions', 'reports', 'sessions', 'admin_user_role', 'permission_role', 'permissions', 'roles', 'admin_users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
