<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Review hardening. Ads: every content change bumps a version (an approval only applies to the version the
 * reviewer confirmed) and records who last edited the content (that administrator may not approve it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_campaigns', function (Blueprint $table) {
            $table->unsignedInteger('content_version')->default(1);
            $table->foreignId('content_edited_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
        });
        // Indexes for the money paths (forOrder, refunds, boost cancellation).
        Schema::table('payments', fn (Blueprint $table) => $table->index('order_id'));
        Schema::table('boosts', fn (Blueprint $table) => $table->index('payment_id'));
        // An unmatched payment refunded from the admin panel.
        DB::statement('ALTER TABLE payment_events DROP CONSTRAINT payment_events_status_check');
        DB::statement("ALTER TABLE payment_events ADD CONSTRAINT payment_events_status_check CHECK (status IN ('received','processed','unmatched','failed','refunded'))");
    }

    public function down(): void
    {
        DB::table('payment_events')->where('status', 'refunded')->update(['status' => 'unmatched']);
        DB::statement('ALTER TABLE payment_events DROP CONSTRAINT payment_events_status_check');
        DB::statement("ALTER TABLE payment_events ADD CONSTRAINT payment_events_status_check CHECK (status IN ('received','processed','unmatched','failed'))");
        Schema::table('boosts', fn (Blueprint $table) => $table->dropIndex(['payment_id']));
        Schema::table('payments', fn (Blueprint $table) => $table->dropIndex(['order_id']));
        Schema::table('ad_campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('content_edited_by_id');
            $table->dropColumn('content_version');
        });
    }
};
