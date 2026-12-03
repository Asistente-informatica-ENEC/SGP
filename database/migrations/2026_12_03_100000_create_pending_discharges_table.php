<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Descargos preparados (por el asistente o el encargado) que esperan a que
     * el encargado genere sus tarjetas. Un bien solo puede tener uno pendiente.
     */
    public function up(): void
    {
        Schema::create('pending_discharges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->unique()->constrained('assets')->cascadeOnDelete();
            $table->foreignId('civil_servant_id')->constrained('civil_servants')->cascadeOnDelete();
            $table->string('type', 20); // descargo | mal_estado
            $table->string('observation', 500);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_discharges');
    }
};
