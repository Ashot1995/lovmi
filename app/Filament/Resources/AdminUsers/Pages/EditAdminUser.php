<?php

namespace App\Filament\Resources\AdminUsers\Pages;

use App\Filament\Resources\AdminUsers\AdminUserResource;
use App\Filament\Support\Access;
use App\Models\AdminUser;
use App\Models\Role;
use App\Services\AuditLogger;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditAdminUser extends EditRecord
{
    protected static string $resource = AdminUserResource::class;

    protected function getHeaderActions(): array
    {
        return [AdminUserResource::resetTwoFactorAction()];
    }

    /** Only these fields ever reach the form: never the password hash, the 2FA secret or the recovery codes. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var AdminUser $record */
        $record = $this->getRecord();

        return [
            'name' => $record->name,
            'email' => $record->email,
            'is_active' => $record->is_active,
            'role_ids' => $record->roles()->pluck('roles.id')->all(),
        ];
    }

    /** @param  AdminUser  $record */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Access::require('admins.manage');
        $self = AdminUserResource::isSelf($record);

        return DB::transaction(function () use ($record, $data, $self): AdminUser {
            $record->fill(['name' => $data['name'], 'email' => $data['email']]);

            // An administrator can never deactivate or demote their own account, whatever the request contains.
            if (! $self && array_key_exists('is_active', $data)) {
                $record->is_active = (bool) $data['is_active'];
            }

            // Your own password is changed on the profile page (which asks for the current one).
            $passwordChanged = ! $self && filled($data['password'] ?? null);
            if ($passwordChanged) {
                $record->password = $data['password'];
            }

            $changed = array_values(array_diff(array_keys($record->getDirty()), ['password']));
            $record->save();

            $metadata = ['changed' => $changed, 'password_changed' => $passwordChanged];
            if (! $self && array_key_exists('role_ids', $data)) {
                $roles = Role::query()->whereKey($data['role_ids'])->get();
                abort_if($roles->isEmpty(), 422);
                $before = $record->roles()->pluck('name')->sort()->values()->all();
                $record->roles()->sync($roles->modelKeys());
                $record->forgetPermissionCache();
                $after = $roles->pluck('name')->sort()->values()->all();
                if ($before !== $after) {
                    $metadata['roles'] = $after;
                }
            }

            if ($passwordChanged || ($record->wasChanged('is_active') && ! $record->is_active)) {
                AdminUserResource::endSessions($record);
            }
            app(AuditLogger::class)->log('admin.update', $record, $metadata);

            return $record;
        });
    }

    protected function afterSave(): void
    {
        // Clear the password inputs so nothing typed stays in the component state.
        $this->data['password'] = null;
        $this->data['password_confirmation'] = null;
    }
}
