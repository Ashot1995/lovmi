<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When Telegram's pre-checkout of an order was approved: a paid-but-not-yet-processed subscription counts as running. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_orders', fn (Blueprint $table) => $table->timestamp('checkout_approved_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('payment_orders', fn (Blueprint $table) => $table->dropColumn('checkout_approved_at'));
    }
};
