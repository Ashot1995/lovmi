<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

class ReportPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('reports.view');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('reports.view');
    }
}
