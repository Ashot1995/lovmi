<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/**
 * Deny-by-default base for every admin panel policy. A subclass opens only what a permission grants.
 * Nothing is ever deletable from the panel: members, reports, moderation actions and audit logs are permanent records.
 */
abstract class AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return false;
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return false;
    }

    public function create(AdminUser $admin): bool
    {
        return false;
    }

    public function update(AdminUser $admin, Model $record): bool
    {
        return false;
    }

    final public function delete(AdminUser $admin, Model $record): bool
    {
        return false;
    }

    final public function deleteAny(AdminUser $admin): bool
    {
        return false;
    }

    final public function forceDelete(AdminUser $admin, Model $record): bool
    {
        return false;
    }

    final public function forceDeleteAny(AdminUser $admin): bool
    {
        return false;
    }

    final public function restore(AdminUser $admin, Model $record): bool
    {
        return false;
    }

    final public function restoreAny(AdminUser $admin): bool
    {
        return false;
    }

    final public function reorder(AdminUser $admin): bool
    {
        return false;
    }

    final public function replicate(AdminUser $admin, Model $record): bool
    {
        return false;
    }
}
