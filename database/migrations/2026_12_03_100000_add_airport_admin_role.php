<?php

use App\Enums\RoleScope;
use App\Support\Permissions\MenuCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
| Airport administrator: a station's manager. The station agents' rights, and adds / manages the users of its own
| station (airport-scope roles only). RoleSeeder has the same role for a fresh database; this only adds rows.
*/
return new class extends Migration
{
    private const LEGACY = ['flights.view', 'flights.operate', 'bookings.view', 'reports.view', 'dcs.access', 'dcs.checkin',
        'gate.access', 'gate.view_all', 'users.manage'];

    public function up(): void
    {
        if (! DB::table('roles')->where('slug', 'airport-admin')->exists()) {
            DB::table('roles')->insert(['slug' => 'airport-admin', 'name' => 'Airport administrator', 'scope' => RoleScope::Airport->value,
                'is_system' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        $roleId = DB::table('roles')->where('slug', 'airport-admin')->value('id');
        $map = MenuCatalog::legacyMap();
        $keys = collect(self::LEGACY)->flatMap(fn (string $key) => $map[$key] ?? [])->unique()->all();
        foreach (DB::table('permissions')->whereIn('key', $keys)->pluck('id') as $permissionId) {
            DB::table('permission_role')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('slug', 'airport-admin')->value('id');
        if ($roleId && ! DB::table('users')->where('role_id', $roleId)->exists()) {
            DB::table('permission_role')->where('role_id', $roleId)->delete();
            DB::table('roles')->where('id', $roleId)->delete();
        }
    }
};
