<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| ticketed_cabin_class — the cabin the passenger paid for. cabin_class follows the seat (a C passenger seated in Y
| has cabin_class Y), so the counter could not tell a downgrade. Existing rows start with their current cabin.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('passenger_segments', function (Blueprint $table) {
            $table->string('ticketed_cabin_class', 1)->nullable()->after('cabin_class');
        });
        DB::table('passenger_segments')->update(['ticketed_cabin_class' => DB::raw('cabin_class')]);
    }

    public function down(): void
    {
        Schema::table('passenger_segments', function (Blueprint $table) {
            $table->dropColumn('ticketed_cabin_class');
        });
    }
};
