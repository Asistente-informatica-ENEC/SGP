<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\FixedAssetsManager;
use Illuminate\Database\Seeder;
use Orchid\Platform\Models\Role;

/**
 * Crea o actualiza los roles de la unidad de activos fijos. Se puede ejecutar
 * varias veces: solo sincroniza nombres y permisos.
 */
class RolesSeeder extends Seeder
{
    public function run(): void
    {
        foreach (FixedAssetsManager::roles() as $slug => [$name, $permissions]) {
            Role::updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'permissions' => array_fill_keys($permissions, true)],
            );
        }

        // La cuenta admin inicial queda con el rol Administrador.
        $admin = User::where('email', 'admin@admin.com')->first();
        $adminRole = Role::where('slug', FixedAssetsManager::ROLE_ADMIN)->first();

        if ($admin && !$admin->inRole($adminRole)) {
            $admin->addRole($adminRole);
        }
    }
}
