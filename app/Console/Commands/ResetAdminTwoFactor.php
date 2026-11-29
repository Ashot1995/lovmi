<?php

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * For an administrator who lost their authenticator app: removes the app secret and recovery codes and
 * ends their sessions (server access is the proof of authority). Two-factor is optional, so they sign in
 * with the password and can enable it again under Profile. Audited.
 */
class ResetAdminTwoFactor extends Command
{
    protected $signature = 'lovmi:admin:reset-2fa {email} {--force : Skip the confirmation}';

    protected $description = 'Remove an administrator\'s two-factor authenticator (lost device). Audited.';

    public function handle(AuditLogger $audit): int
    {
        $admin = AdminUser::query()->where('email', (string) $this->argument('email'))->first();
        if ($admin === null) {
            $this->error('No administrator with that email.');

            return self::FAILURE;
        }
        if (blank($admin->getAppAuthenticationSecret())) {
            $this->info('This administrator has no authenticator enrolled. Nothing to do.');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm("Remove the authenticator of {$admin->email} and end their sessions?")) {
            return self::SUCCESS;
        }

        $admin->saveAppAuthenticationSecret(null);
        $admin->saveAppAuthenticationRecoveryCodes(null);
        DB::table('sessions')->where('user_id', $admin->id)->delete();
        $audit->log('admin.reset_2fa', $admin, ['via' => 'console']);
        $this->info('Two-factor removed. The administrator signs in with email and password and can enable it again under Profile.');

        return self::SUCCESS;
    }
}
