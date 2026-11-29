<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

class ModerationActionPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('moderation.history');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('moderation.history');
    }
}
