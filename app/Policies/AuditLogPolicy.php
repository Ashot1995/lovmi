<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

class AuditLogPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('audit.view');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('audit.view');
    }
}
