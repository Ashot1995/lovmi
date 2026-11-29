<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/** Subscriptions are read-only records; grants, extensions and revocations go through SubscriptionService actions. */
class SubscriptionPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('subscriptions.manage') || $admin->hasPermission('payments.view');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $this->viewAny($admin);
    }
}
