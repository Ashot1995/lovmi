<?php

namespace App\Filament\Resources\AdminUsers\Pages;

use App\Filament\Resources\AdminUsers\AdminUserResource;
use App\Filament\Support\Access;
use App\Models\AdminUser;
use App\Models\Role;
use App\Services\AuditLogger;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateAdminUser extends CreateRecord
{
    protected static string $resource = AdminUserResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        Access::require('admins.manage');

        return DB::transaction(function () use ($data): AdminUser {
            $roles = Role::query()->whereKey($data['role_ids'] ?? [])->get();
            abort_if($roles->isEmpty(), 422);

            // The model's "hashed" cast hashes the password; it is never logged.
            $admin = AdminUser::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $admin->roles()->sync($roles->modelKeys());

            app(AuditLogger::class)->log('admin.create', $admin, ['roles' => $roles->pluck('name')->all(), 'is_active' => $admin->is_active]);

            return $admin;
        });
    }

    protected function getRedirectUrl(): string
    {
        return AdminUserResource::getUrl('index');
    }
}
