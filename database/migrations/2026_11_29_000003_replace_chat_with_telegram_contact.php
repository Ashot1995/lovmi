<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lovmi stops relaying chat messages: mutual matches now talk directly on Telegram.
 *
 * - Matches and profiles are not touched.
 * - Stored chat data is removed, as the privacy policy already promised (messages were kept only
 *   until delivery): undelivered message bodies, conversation shells and old contact-share records.
 * - Chat-mode conversation states and pending chat notifications are cleared.
 * - Members record consent to their Telegram profile being shown to mutual matches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('contact_consent_at')->nullable();
            // How a match can reach this member on Telegram: 'username' (t.me link) or 'link'
            // (tg://user?id= link, only when the member's privacy settings allow it), or null.
            $table->string('contact_method', 10)->nullable();
            $table->timestamp('contact_checked_at')->nullable();
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_contact_method_check CHECK (contact_method IS NULL OR contact_method IN ('username','link'))");

        DB::statement('ALTER TABLE legal_consents DROP CONSTRAINT legal_consents_document_check');
        DB::statement("ALTER TABLE legal_consents ADD CONSTRAINT legal_consents_document_check CHECK (document IN ('terms','privacy','age_18','purchase_terms','contact_sharing'))");

        DB::table('conversation_states')->where('flow', 'chat')->delete();
        DB::table('notifications')->whereIn('type', ['message_received', 'contact_shared'])->whereIn('status', ['pending', 'sending'])
            ->update(['status' => 'skipped', 'error' => 'chat_removed', 'updated_at' => now()]);

        Schema::dropIfExists('conversation_messages');
        Schema::dropIfExists('contact_shares');
        Schema::dropIfExists('conversations');
    }

    public function down(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->unique()->constrained('matches')->cascadeOnDelete();
            $table->string('status', 8)->default('open');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
        });
        Schema::create('conversation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->text('body');
            $table->timestamp('created_at');
            $table->index(['conversation_id', 'id']);
            $table->index('sender_id');
        });
        Schema::create('contact_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('matches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('shared_at');
            $table->unique(['match_id', 'user_id']);
        });
        // Consent rows of the new type cannot satisfy the old constraint.
        DB::table('legal_consents')->where('document', 'contact_sharing')->delete();
        DB::statement('ALTER TABLE legal_consents DROP CONSTRAINT legal_consents_document_check');
        DB::statement("ALTER TABLE legal_consents ADD CONSTRAINT legal_consents_document_check CHECK (document IN ('terms','privacy','age_18','purchase_terms'))");
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_contact_method_check');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['contact_consent_at', 'contact_method', 'contact_checked_at']));
    }
};
