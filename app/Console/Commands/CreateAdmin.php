<?php

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Models\Role;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdmin extends Command
{
    protected $signature = 'lovmi:admin:create {--name=} {--email=} {--role=super_admin}';

    protected $description = 'Create an administrator. The password is always asked for interactively and never echoed.';

    public function handle(AuditLogger $audit): int
    {
        $name = $this->option('name') ?: $this->ask('Name');
        $email = $this->option('email') ?: $this->ask('Email');
        $role = Role::query()->where('name', $this->option('role'))->first();

        if ($role === null) {
            $this->error('Unknown role. Available: '.Role::query()->pluck('name')->implode(', '));

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min 12 characters, upper and lower case, a number and a symbol)');
        if ($password !== (string) $this->secret('Repeat the password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        $validator = Validator::make(compact('name', 'email', 'password'), [
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:255', 'unique:admin_users,email'],
            'password' => ['required', Password::defaults()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $admin = AdminUser::query()->create(['name' => $name, 'email' => $email, 'password' => $password, 'is_active' => true]);
        $admin->roles()->attach($role);
        $audit->log('admin.create', $admin, ['role' => $role->name, 'via' => 'console']);

        $this->info("Administrator created with role {$role->name}. Two-factor authentication is optional and can be enabled under Profile.");

        return self::SUCCESS;
    }
}
