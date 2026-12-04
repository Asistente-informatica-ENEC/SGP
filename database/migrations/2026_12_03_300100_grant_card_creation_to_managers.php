<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Crear y editar tarjetas de asignación pasa a ser solo del encargado (y del
 * administrador). Se agrega el permiso a esos roles si ya existen; en una
 * instalación nueva lo pone RolesSeeder.
 */
return new class extends Migration
{
    private const PERMISSION = 'sgp.responsability_cards.create';

    private const ROLES = ['administrador', 'encargado_activos'];

    public function up(): void
    {
        $this->setPermission(true);
    }

    public function down(): void
    {
        $this->setPermission(false);
    }

    private function setPermission(bool $grant): void
    {
        foreach (DB::table('roles')->whereIn('slug', self::ROLES)->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true) ?: [];

            if ($grant) {
                $permissions[self::PERMISSION] = true;
            } else {
                unset($permissions[self::PERMISSION]);
            }

            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions)]);
        }
    }
};
