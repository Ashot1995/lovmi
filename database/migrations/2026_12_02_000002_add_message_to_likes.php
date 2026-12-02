<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 💌 Like with a personal message: the short text the liker wrote, shown to the recipient before they decide.
 * One like per pair (unique), so one message per pair. It goes with the like: removed when the like is (account
 * deletion, block). Not a chat: there are no replies; after a match people talk on Telegram. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('likes', function (Blueprint $table) {
            $table->string('message', 300)->nullable();
        });
        DB::statement('ALTER TABLE likes ADD CONSTRAINT likes_message_check CHECK (message IS NULL OR (char_length(message) BETWEEN 1 AND 300))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE likes DROP CONSTRAINT IF EXISTS likes_message_check');
        Schema::table('likes', function (Blueprint $table) {
            $table->dropColumn('message');
        });
    }
};
