<?php

namespace App\Policies;

use App\Models\AdminUser;
use Illuminate\Database\Eloquent\Model;

/**
 * Campaigns are created and edited with ads.manage and reviewed with ads.review. An ended campaign is
 * final. Campaigns are never deleted: their aggregate statistics stay on record.
 */
class AdCampaignPolicy extends AdminPolicy
{
    public function viewAny(AdminUser $admin): bool
    {
        return $admin->hasPermission('ads.manage') || $admin->hasPermission('ads.review');
    }

    public function view(AdminUser $admin, Model $record): bool
    {
        return $this->viewAny($admin);
    }

    public function create(AdminUser $admin): bool
    {
        return $admin->hasPermission('ads.manage');
    }

    public function update(AdminUser $admin, Model $record): bool
    {
        return $admin->hasPermission('ads.manage') && $record->getAttribute('status') !== 'ended';
    }
}
