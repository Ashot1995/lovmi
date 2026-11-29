<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/** The Telegram payment inbox, read-only, for investigating unmatched or failed events. */
class PaymentEventPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('payments.view');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('payments.view');
    }
}
