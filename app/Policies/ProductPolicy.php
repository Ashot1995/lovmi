<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/** Products are read with monetization.view and changed (activation, quantity, price) with monetization.manage. Never created or deleted. */
class ProductPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('monetization.view');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('monetization.view');
    }

    public function update(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('monetization.manage');
    }
}
