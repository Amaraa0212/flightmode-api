<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * All flights: "Change the schedule after check-in / boarding / baggage". Without it a flight whose passengers are
 * checked in or boarded, or that has bags, keeps its time, aircraft and route. Given to no role: tick it on the roles
 * that may. Menus were edited by hand on production, so the permission is added to the flights menu as it is now.
 */
return new class extends Migration
{
    private const KEY = 'flights.edit_after_checkin';

    public function up(): void
    {
        $update = DB::table('permissions')->where('key', 'flights.update')->first();
        if (! $update || DB::table('permissions')->where('key', self::KEY)->exists()) {
            return;
        }
        $menu = DB::table('menus')->where('id', $update->menu_id)->value('name') ?? 'All flights';

        DB::table('permissions')->insert([
            'menu_id' => $update->menu_id,
            'key' => self::KEY,
            'action' => 'edit_after_checkin',
            'name' => "{$menu}: Change the schedule after check-in / boarding / baggage",
            'category' => 'flights',
            'order' => (int) DB::table('permissions')->where('menu_id', $update->menu_id)->max('order') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', self::KEY)->delete();
    }
};
