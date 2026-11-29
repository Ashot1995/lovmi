<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reference data only (roles, permissions, real cities). No member data, no fictional profiles.
 */
return new class extends Migration
{
    public const PERMISSIONS = [
        'dashboard.view' => 'View dashboard metrics',
        'users.view' => 'View members and their profiles',
        'users.note' => 'Add moderation notes',
        'users.warn' => 'Warn members',
        'users.suspend' => 'Suspend members',
        'users.ban' => 'Ban members',
        'users.restore' => 'Restore members',
        'reports.view' => 'View reports',
        'reports.manage' => 'Assign and resolve reports',
        'profiles.review' => 'Approve or reject profiles and photos',
        'appeals.manage' => 'Review appeals',
        'moderation.history' => 'View moderation history',
        'audit.view' => 'View the audit log',
        'admins.manage' => 'Manage administrator accounts',
        'settings.manage' => 'Change application settings',
    ];

    public const ROLES = [
        'super_admin' => ['Super administrator', ['*']],
        'moderator' => ['Moderator', [
            'dashboard.view', 'users.view', 'users.note', 'users.warn', 'users.suspend', 'users.ban', 'users.restore',
            'reports.view', 'reports.manage', 'profiles.review', 'appeals.manage', 'moderation.history',
        ]],
        'support' => ['Support administrator', [
            'dashboard.view', 'users.view', 'users.note', 'reports.view', 'moderation.history',
        ]],
        'analyst' => ['Analytics viewer', ['dashboard.view']],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
        }
        $permissionIds = DB::table('permissions')->pluck('id', 'name');

        foreach (self::ROLES as $name => [$label, $permissions]) {
            DB::table('roles')->insertOrIgnore(['name' => $name, 'label' => $label]);
            $roleId = DB::table('roles')->where('name', $name)->value('id');
            $names = $permissions === ['*'] ? array_keys(self::PERMISSIONS) : $permissions;
            foreach ($names as $permission) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionIds[$permission]]);
            }
        }

        // [en, hy, ru, lat, lng, population]
        $cities = [
            ['Yerevan', 'Երևան', 'Ереван', 40.18, 44.51, 1090000],
            ['Gyumri', 'Գյումրի', 'Гюмри', 40.79, 43.85, 112000],
            ['Vanadzor', 'Վանաձոր', 'Ванадзор', 40.81, 44.49, 76000],
            ['Vagharshapat', 'Վաղարշապատ', 'Вагаршапат', 40.16, 44.29, 46000],
            ['Abovyan', 'Աբովյան', 'Абовян', 40.27, 44.63, 44000],
            ['Kapan', 'Կապան', 'Капан', 39.21, 46.41, 42000],
            ['Hrazdan', 'Հրազդան', 'Раздан', 40.50, 44.77, 40000],
            ['Armavir', 'Արմավիր', 'Армавир', 40.15, 44.04, 28000],
            ['Artashat', 'Արտաշատ', 'Арташат', 39.95, 44.55, 19000],
            ['Ijevan', 'Իջևան', 'Иджеван', 40.88, 45.15, 20000],
            ['Gavar', 'Գավառ', 'Гавар', 40.35, 45.13, 19000],
            ['Goris', 'Գորիս', 'Горис', 39.51, 46.34, 20000],
            ['Charentsavan', 'Չարենցավան', 'Чаренцаван', 40.40, 44.64, 20000],
            ['Ararat', 'Արարատ', 'Арарат', 39.83, 44.70, 20000],
            ['Masis', 'Մասիս', 'Масис', 40.07, 44.44, 20000],
            ['Ashtarak', 'Աշտարակ', 'Аштарак', 40.30, 44.36, 18000],
            ['Sevan', 'Սևան', 'Севан', 40.55, 44.95, 19000],
            ['Dilijan', 'Դիլիջան', 'Дилижан', 40.74, 44.86, 17000],
            ['Sisian', 'Սիսիան', 'Сисиан', 39.52, 46.03, 14000],
            ['Alaverdi', 'Ալավերդի', 'Алаверди', 41.10, 44.66, 13000],
            ['Stepanavan', 'Ստեփանավան', 'Степанаван', 41.01, 44.38, 13000],
            ['Artik', 'Արթիկ', 'Артик', 40.62, 43.97, 19000],
            ['Spitak', 'Սպիտակ', 'Спитак', 40.84, 44.27, 13000],
            ['Yeghegnadzor', 'Եղեգնաձոր', 'Ехегнадзор', 39.76, 45.33, 7000],
            ['Jermuk', 'Ջերմուկ', 'Джермук', 39.84, 45.67, 4000],
            ['Tsaghkadzor', 'Ծաղկաձոր', 'Цахкадзор', 40.53, 44.72, 1000],
        ];
        foreach ($cities as [$en, $hy, $ru, $lat, $lng, $population]) {
            DB::table('cities')->insertOrIgnore([
                'country_code' => 'AM', 'name_en' => $en, 'name_hy' => $hy, 'name_ru' => $ru,
                'latitude' => $lat, 'longitude' => $lng, 'population' => $population,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('cities')->where('country_code', 'AM')->delete();
        DB::table('permission_role')->delete();
        DB::table('roles')->delete();
        DB::table('permissions')->delete();
    }
};
