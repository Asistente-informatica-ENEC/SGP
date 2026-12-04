<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Deja listos los roles del sistema: Administrador, Encargado de Activos
     * Fijos y Asistente de Activos Fijos, con sus permisos. No crea usuarios:
     * las cuentas las crea el administrador desde Usuarios.
     */
    public function run(): void
    {
        $this->call(RolesSeeder::class);
    }
}
