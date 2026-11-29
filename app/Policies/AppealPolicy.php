<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

class AppealPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('appeals.manage');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('appeals.manage');
    }
}
