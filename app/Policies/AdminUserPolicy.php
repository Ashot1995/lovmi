<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

class AdminUserPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('admins.manage');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('admins.manage');
    }

    public function create(AdminUser $admin): bool
    {
        return $admin->hasPermission('admins.manage');
    }

    public function update(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('admins.manage');
    }
}
