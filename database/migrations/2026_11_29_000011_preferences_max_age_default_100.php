<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Ages go up to 100 now: new preference rows default to 18–100 so a 100-year-old member can be found. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE user_preferences ALTER COLUMN max_age SET DEFAULT 100');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE user_preferences ALTER COLUMN max_age SET DEFAULT 99');
    }
};
