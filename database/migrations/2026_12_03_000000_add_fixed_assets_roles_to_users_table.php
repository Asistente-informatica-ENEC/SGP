<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Vincula cada usuario con su registro de funcionario y marca al
     * encargado de activos fijos vigente (solo uno a la vez).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('civil_servant_id')
                ->nullable()
                ->unique()
                ->constrained('civil_servants')
                ->nullOnDelete();

            $table->boolean('is_asset_manager')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['civil_servant_id']);
            $table->dropUnique(['civil_servant_id']);
            $table->dropIndex(['is_asset_manager']);
            $table->dropColumn(['civil_servant_id', 'is_asset_manager']);
        });
    }
};
