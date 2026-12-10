<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Izolace klientů (firewall fn-lan) se zapíná přepínačem u zařízení místo
 * seznamu ID v Nastavení → Síť (lan_isolation_devices). Stávající seznam se
 * převede do sloupce a nastavení se smaže; down() ho poskládá zpět.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->boolean('lan_isolation')->default(false);
        });

        $raw = (string) DB::table('config')->where('name', 'lan_isolation_devices')->value('value');
        $ids = array_values(array_unique(array_filter(array_map(
            'intval',
            preg_split('/[\s,;]+|\\\\n/', $raw, -1, PREG_SPLIT_NO_EMPTY)
        ))));
        if ($ids) {
            DB::table('devices')->whereIn('id', $ids)->update(['lan_isolation' => 1]);
        }
        DB::table('config')->where('name', 'lan_isolation_devices')->delete();
    }

    public function down(): void
    {
        $ids = DB::table('devices')->where('lan_isolation', 1)->orderBy('id')->pluck('id')->all();
        DB::table('config')->updateOrInsert(['name' => 'lan_isolation_devices'], ['value' => implode("\n", $ids)]);

        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('lan_isolation');
        });
    }
};
