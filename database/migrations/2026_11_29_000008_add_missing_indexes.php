<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for foreign keys to users (ON DELETE SET NULL: without an index, purging one account scans
 * each table) and for the audit-log action filters. Additive only.
 */
return new class extends Migration
{
    private const INDEXES = [
        ['users', 'last_skipped_user_id'],
        ['subscriptions', 'user_id'],
        ['payment_orders', 'user_id'],
        ['ad_impressions', 'user_id'],
        ['matches', 'ended_by_id'],
        ['account_deletion_requests', 'user_id'],
        ['moderation_actions', 'report_id'],
        ['audit_logs', 'action'],
        ['financial_audit_logs', 'action'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            Schema::table($table, fn (Blueprint $t) => $t->index($column));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex([$column]));
        }
    }
};
