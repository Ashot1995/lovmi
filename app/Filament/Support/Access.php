<?php

namespace App\Filament\Support;

use App\Models\AdminUser;

/** Single place where the panel asks "may the signed-in administrator do this?". */
class Access
{
    public static function admin(): ?AdminUser
    {
        $admin = auth('admin')->user();

        return $admin instanceof AdminUser ? $admin : null;
    }

    public static function can(string $permission): bool
    {
        return (bool) static::admin()?->hasPermission($permission);
    }

    public static function canAny(string ...$permissions): bool
    {
        foreach ($permissions as $permission) {
            if (static::can($permission)) {
                return true;
            }
        }

        return false;
    }

    /** Server-side guard used inside every mutating action, regardless of what the UI showed. */
    public static function require(string ...$permissions): AdminUser
    {
        foreach ($permissions as $permission) {
            abort_unless(static::can($permission), 403);
        }

        return static::admin() ?? abort(403);
    }
}
