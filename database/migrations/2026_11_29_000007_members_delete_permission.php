<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Deleting a member's account from the admin panel: super administrators only. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['name' => 'members.delete', 'label' => 'Delete member accounts']);
        $permissionId = DB::table('permissions')->where('name', 'members.delete')->value('id');
        $roleId = DB::table('roles')->where('name', 'super_admin')->value('id');
        if ($permissionId && $roleId) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', 'members.delete')->value('id');
        DB::table('permission_role')->where('permission_id', $permissionId)->delete();
        DB::table('permissions')->where('name', 'members.delete')->delete();
    }
};
