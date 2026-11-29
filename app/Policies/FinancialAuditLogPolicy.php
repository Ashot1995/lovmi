<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/** Append-only financial audit trail: read with monetization.view, never changed. */
class FinancialAuditLogPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('monetization.view');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('monetization.view');
    }
}
