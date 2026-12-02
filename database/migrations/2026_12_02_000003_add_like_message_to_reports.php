<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report against someone who sent the reporter a 💌 personal message keeps that message in its own column,
 * so the reporter's own details never overwrite it and cannot imitate it. Kept with the report (the like
 * itself may be deleted, e.g. by a block). Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('like_message', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('like_message');
        });
    }
};
