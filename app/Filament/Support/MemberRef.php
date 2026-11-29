<?php

namespace App\Filament\Support;

use App\Filament\Resources\Members\MemberResource;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** How monetisation screens refer to a member: public id (and display name), linked only with users.view. */
class MemberRef
{
    public static function label(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $name = $user->profile?->display_name;

        return $name ? $user->public_id.' · '.$name : $user->public_id;
    }

    public static function url(?int $userId): ?string
    {
        return $userId !== null && Access::can('users.view') ? MemberResource::getUrl('view', ['record' => $userId]) : null;
    }

    /** Search a query with a `user` relation by member public id or display name. */
    public static function search(Builder $query, string $search): Builder
    {
        $like = '%'.addcslashes(trim($search), '%_\\').'%';

        return $query->whereHas('user', fn (Builder $user) => $user->where('public_id', 'ilike', $like)
            ->orWhereHas('profile', fn (Builder $profile) => $profile->where('display_name', 'ilike', $like)));
    }
}
