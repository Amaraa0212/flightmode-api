<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Agency portal "Reports" (PNL and station report of the quota flights, the agency's own passengers only), and the
 * agency menus in English. Menus were edited by hand on production: only names still as first seeded are renamed.
 */
return new class extends Migration
{
    private const NAMES = [
        'Нүүр' => 'Home',
        'Шинэ захиалга' => 'New booking',
        'Захиалга удирдах' => 'Manage bookings',
        'Суудал hold хийх' => 'Hold seats',
        'Hold-ууд' => 'Holds',
        'Миний квот' => 'My quotas',
        'Миний данс' => 'My account',
        'Тээвэрлэлтийн нөхцөл' => 'Conditions of carriage',
    ];

    public function up(): void
    {
        foreach (self::NAMES as $mn => $en) {
            $menus = DB::table('menus')->where('path', 'like', '/agency%')->where('name', $mn)->pluck('id');
            DB::table('menus')->whereIn('id', $menus)->update(['name' => $en, 'updated_at' => now()]);
            DB::table('permissions')->whereIn('menu_id', $menus)->where('name', 'like', $mn.':%')
                ->update(['name' => DB::raw('REPLACE(name, '.DB::getPdo()->quote($mn).', '.DB::getPdo()->quote($en).')')]);
        }

        $quotas = DB::table('menus')->where('path', '/agency/quotas')->first();
        if (! $quotas || DB::table('menus')->where('key', 'agency_reports')->exists()) {
            return;
        }
        DB::table('menus')->where('menu_group_id', $quotas->menu_group_id)->where('parent_id', $quotas->parent_id)
            ->where('order', '>', $quotas->order)->increment('order');
        $menu = DB::table('menus')->insertGetId([
            'menu_group_id' => $quotas->menu_group_id,
            'parent_id' => $quotas->parent_id,
            'key' => 'agency_reports',
            'name' => 'Reports',
            'icon' => 'BarChart3',
            'path' => '/agency/reports',
            'scopes' => json_encode(['agency']),
            'order' => $quotas->order + 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // every role with the agency portal
        $id = DB::table('permissions')->insertGetId([
            'menu_id' => $menu,
            'key' => 'agency_reports.view',
            'action' => 'view',
            'name' => 'Reports: View',
            'category' => 'agency_reports',
            'order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $roles = DB::table('permission_role')->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.key', 'agency.portal')->pluck('permission_role.role_id')->unique();
        DB::table('permission_role')->insert($roles->map(fn ($role) => ['permission_id' => $id, 'role_id' => $role])->values()->all());
    }

    public function down(): void
    {
        DB::table('menus')->where('key', 'agency_reports')->delete();
    }
};
