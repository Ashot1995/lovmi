<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

class ProfilePolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('profiles.review');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('profiles.review');
    }
}
