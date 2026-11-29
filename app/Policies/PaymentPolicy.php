<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/** Payments are permanent financial records: viewable with payments.view, refunded only through RefundService. */
class PaymentPolicy extends AdminPolicy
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
