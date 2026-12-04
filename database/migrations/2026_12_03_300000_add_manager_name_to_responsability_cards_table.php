<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nombre del encargado de activos fijos que firma cada tarjeta. Se guarda al
 * emitirla para que, al cambiar de encargado, las tarjetas anteriores sigan
 * saliendo con el nombre de quien las firmó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('responsability_cards', function (Blueprint $table) {
            $table->string('manager_name')->nullable()->after('role');
        });

        // Las tarjetas existentes quedan a nombre del encargado vigente, si ya hay uno
        $name = DB::table('users')
            ->join('civil_servants', 'civil_servants.id', '=', 'users.civil_servant_id')
            ->where('users.is_asset_manager', true)
            ->value('civil_servants.name');

        if ($name) {
            DB::table('responsability_cards')->whereNull('manager_name')->update(['manager_name' => $name]);
        }
    }

    public function down(): void
    {
        Schema::table('responsability_cards', function (Blueprint $table) {
            $table->dropColumn('manager_name');
        });
    }
};
