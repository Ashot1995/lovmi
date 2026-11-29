<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** An unmatched payment is claimed ('refunding') while the admin panel refunds it through Telegram. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE payment_events DROP CONSTRAINT payment_events_status_check');
        DB::statement("ALTER TABLE payment_events ADD CONSTRAINT payment_events_status_check CHECK (status IN ('received','processed','unmatched','failed','refunded','refunding'))");
    }

    public function down(): void
    {
        DB::table('payment_events')->where('status', 'refunding')->update(['status' => 'unmatched']);
        DB::statement('ALTER TABLE payment_events DROP CONSTRAINT payment_events_status_check');
        DB::statement("ALTER TABLE payment_events ADD CONSTRAINT payment_events_status_check CHECK (status IN ('received','processed','unmatched','failed','refunded'))");
    }
};
