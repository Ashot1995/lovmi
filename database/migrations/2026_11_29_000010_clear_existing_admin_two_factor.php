<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner decision (2026-11-29): no administrator is asked for a verification code at sign-in. Authenticators
 * enrolled while two-factor was mandatory are removed once, so every existing administrator signs in with
 * email and password. Accounts, passwords, roles and sessions are untouched. Two-factor stays available:
 * an administrator who enables it again under Profile opts in and is then challenged. One audit row each.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('admin_users')->whereNotNull('app_authentication_secret')->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($ids): void {
            DB::table('admin_users')->whereIn('id', $ids)->update([
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
            ]);

            $now = now();
            DB::table('audit_logs')->insert($ids->map(fn (int $id) => [
                'admin_user_id' => null,
                'action' => 'admin.reset_2fa',
                'subject_type' => 'AdminUser',
                'subject_id' => $id,
                'metadata' => json_encode(['via' => 'migration', 'reason' => 'two-factor no longer mandatory']),
                'ip_address' => null,
                'created_at' => $now,
            ])->all());
        });
    }

    /** Removed authenticator secrets cannot be restored; administrators re-enable two-factor under Profile. */
    public function down(): void {}
};
