<?php

namespace App\Services;

use App\Models\CivilServant;
use App\Models\ResponsabilityCard;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Roles de la unidad de activos fijos y el encargado vigente.
 *
 * El encargado vigente es un solo usuario: firma todas las tarjetas y es el
 * responsable de los bienes en mal estado, sin importar quién opere el sistema.
 */
class FixedAssetsManager
{
    public const ROLE_ADMIN = 'administrador';

    public const ROLE_MANAGER = 'encargado_activos';

    public const ROLE_ASSISTANT = 'asistente_activos';

    /** Permisos SGP del día a día, comunes a encargado y asistente. */
    public const DAILY_PERMISSIONS = [
        'platform.index',
        'platform.systems.attachment',
        'sgp.civil_servants.view',
        'sgp.assets.view',
        'sgp.positions.view',
        'sgp.responsability_cards.view',
        'sgp.reports.view',
        'sgp.profile.view',
    ];

    /** Lo que solo el encargado (y el administrador) puede hacer. */
    public const MANAGER_PERMISSIONS = [
        'sgp.bad_condition.view',
        'sgp.responsability_cards.create',
        'sgp.discharges.issue',
        'sgp.assets.write_off',
        'sgp.assets.delete',
        'sgp.responsability_cards.delete',
    ];

    public const SYSTEM_PERMISSIONS = [
        'platform.systems.users',
        'platform.systems.roles',
    ];

    /** Estados que solo puede asignar o revertir quien tenga sgp.assets.write_off. */
    public const WRITE_OFF_STATES = ['DE BAJA', 'SUSTRAÍDO'];

    /**
     * Permisos por rol: [slug => [nombre, permisos]].
     *
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function roles(): array
    {
        return [
            self::ROLE_ADMIN => ['Administrador', array_merge(self::DAILY_PERMISSIONS, self::MANAGER_PERMISSIONS, self::SYSTEM_PERMISSIONS)],
            self::ROLE_MANAGER => ['Encargado de Activos Fijos', array_merge(self::DAILY_PERMISSIONS, self::MANAGER_PERMISSIONS)],
            self::ROLE_ASSISTANT => ['Asistente de Activos Fijos', self::DAILY_PERMISSIONS],
        ];
    }

    public function current(): ?User
    {
        return User::with('civilServant.position')->where('is_asset_manager', true)->first();
    }

    public function currentServant(): ?CivilServant
    {
        return $this->current()?->civilServant;
    }

    /**
     * Mensaje para cuando una operación necesita al encargado vigente y no hay uno válido.
     */
    public function missingMessage(): string
    {
        $user = $this->current();

        if (!$user) {
            return 'No hay un encargado de activos fijos vigente. El administrador debe marcarlo en Usuarios › Editar › "Marcar como encargado vigente".';
        }

        return "El encargado vigente ({$user->name}) no tiene un funcionario vinculado. El administrador debe vincularlo en Usuarios › Editar.";
    }

    /**
     * Antes de que cambie el encargado (o su funcionario), las tarjetas que
     * aún no tenían firma guardada quedan a nombre del encargado saliente.
     * Lo histórico conserva su nombre; lo nuevo saldrá con el del nuevo.
     */
    public function freezeUnsignedCards(): void
    {
        $name = $this->currentServant()?->name;

        if ($name) {
            ResponsabilityCard::whereNull('manager_name')->update(['manager_name' => $name]);
        }
    }

    /**
     * Deja a $user como único encargado vigente.
     *
     * @throws ValidationException
     */
    public function designate(User $user): void
    {
        $user->load('roles');

        if (!$user->inRole(self::ROLE_MANAGER)) {
            throw ValidationException::withMessages([
                'user.is_asset_manager' => 'Solo un usuario con el rol "Encargado de Activos Fijos" puede ser el encargado vigente.',
            ]);
        }

        if (!$user->civil_servant_id) {
            throw ValidationException::withMessages([
                'user.civil_servant_id' => 'Vincule primero el funcionario de este usuario; su nombre y cargo aparecen en la firma de las tarjetas.',
            ]);
        }

        DB::transaction(function () use ($user) {
            $this->freezeUnsignedCards();
            User::where('is_asset_manager', true)->whereKeyNot($user->id)->update(['is_asset_manager' => false]);
            $user->forceFill(['is_asset_manager' => true])->save();
        });
    }
}
