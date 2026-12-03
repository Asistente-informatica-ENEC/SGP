<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CivilServant;
use App\Models\PendingDischarge;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Descargos en dos pasos:
 * 1. El asistente o el encargado prepara el descargo (desde Bienes o el Kardex).
 *    El bien sigue ASIGNADO pero queda bloqueado.
 * 2. El encargado genera las tarjetas desde la bandeja escribiendo a mano el
 *    número de la primera; las demás toman los consecutivos. En ese momento
 *    cambian los estados.
 */
class PendingDischargeService
{
    public function __construct(
        private ResponsabilityCardService $cards,
        private FixedAssetsManager $manager,
    ) {
    }

    /**
     * Prepara descargos para bienes asignados.
     *
     * @param array<int, string>|string $observations Observación por bien (id => texto) o una para todos
     * @param int|null $servantId Si se indica, todos los bienes deben estar asignados a ese funcionario
     *
     * @return Collection<int, PendingDischarge>
     *
     * @throws ValidationException
     */
    public function request(array $assetIds, string $type, array|string $observations, ?User $requester, ?int $servantId = null, string $errorKey = 'assets'): Collection
    {
        if (!array_key_exists($type, PendingDischarge::TYPES)) {
            throw ValidationException::withMessages([$errorKey => 'Tipo de descargo no válido.']);
        }

        $assets = Asset::with(['latestAssignment.responsabilityCard', 'pendingDischarge'])
            ->whereIn('id', $assetIds)
            ->get();

        $problems = [];

        foreach ($assets as $asset) {
            $card = $asset->latestAssignment?->responsabilityCard;

            if ($asset->pendingDischarge) {
                $problems[] = "{$asset->sicoin} ya tiene un descargo pendiente";
            } elseif ($asset->state !== 'ASIGNADO' || !$card || $card->type !== 'asignacion') {
                $problems[] = "{$asset->sicoin} no está asignado";
            } elseif ($servantId && (int) $card->civil_servant_id !== $servantId) {
                $problems[] = "{$asset->sicoin} no está asignado a este funcionario";
            }
        }

        if ($assets->isEmpty()) {
            $problems[] = 'no se encontraron los bienes seleccionados';
        }

        if ($problems) {
            throw ValidationException::withMessages([
                $errorKey => 'No se preparó ningún descargo: ' . implode('; ', $problems) . '.',
            ]);
        }

        return DB::transaction(fn () => $assets->map(fn (Asset $asset) => PendingDischarge::create([
            'asset_id' => $asset->id,
            'civil_servant_id' => $asset->latestAssignment->responsabilityCard->civil_servant_id,
            'type' => $type,
            'observation' => trim(is_array($observations) ? (string) ($observations[$asset->id] ?? '') : $observations),
            'requested_by' => $requester?->id,
        ])));
    }

    /**
     * Cancela descargos pendientes; los bienes siguen asignados como estaban.
     */
    public function cancel(array $pendingIds): int
    {
        return PendingDischarge::whereIn('id', $pendingIds)->delete();
    }

    /**
     * Genera las tarjetas de los descargos pendientes indicados.
     *
     * Por cada funcionario se emiten constancias de descargo (una por hoja) con
     * números consecutivos a partir de $firstDischargeCode. Los bienes en mal
     * estado pasan además a tarjetas de mal estado del encargado vigente, a
     * partir de $firstBadConditionCode.
     *
     * @return array{descargo: array<int, array{servant: string, codes: string[]}>, mal_estado: string[], manager: ?string}
     *
     * @throws ValidationException
     */
    public function issue(array $pendingIds, ?string $firstDischargeCode, ?string $firstBadConditionCode): array
    {
        $pending = PendingDischarge::with(['asset.latestAssignment.responsabilityCard', 'civilServant.position'])
            ->whereIn('id', $pendingIds)
            ->get();

        if ($pending->isEmpty()) {
            throw ValidationException::withMessages(['pending_ids' => 'Seleccione al menos un descargo pendiente.']);
        }

        $firstDischargeCode = trim((string) $firstDischargeCode);
        $firstBadConditionCode = trim((string) $firstBadConditionCode);
        $badCondition = $pending->where('type', 'mal_estado');
        $manager = null;

        $errors = [];

        if ($firstDischargeCode === '') {
            $errors['first_discharge_code'] = 'Escriba el número de la primera tarjeta de descargo.';
        }

        if ($badCondition->isNotEmpty()) {
            $manager = $this->manager->currentServant();

            if (!$manager) {
                $errors['first_bad_condition_code'] = $this->manager->missingMessage();
            } elseif ($firstBadConditionCode === '') {
                $errors['first_bad_condition_code'] = 'Escriba el número de la primera tarjeta de mal estado.';
            }
        }

        $moved = $pending->filter(fn (PendingDischarge $p) => !$p->asset
            || !$this->cards->isCurrentlyAssignedTo($p->asset, $p->civil_servant_id));

        if ($moved->isNotEmpty()) {
            $errors['pending_ids'] = 'Estos bienes ya no están asignados al funcionario del descargo; cancele sus pendientes: '
                . $moved->map(fn ($p) => $p->asset?->sicoin ?? "#{$p->asset_id}")->implode(', ') . '.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($pending, $badCondition, $manager, $firstDischargeCode, $firstBadConditionCode) {
            $result = ['descargo' => [], 'mal_estado' => [], 'manager' => $manager?->name];
            $nextCode = $firstDischargeCode;

            $byServant = $pending->groupBy('civil_servant_id')
                ->sortBy(fn (Collection $group) => $group->first()->civilServant->name);

            foreach ($byServant as $group) {
                /** @var CivilServant $servant */
                $servant = $group->first()->civilServant;
                $group = $group->sortBy(fn (PendingDischarge $p) => $p->asset->sicoin);

                $codes = $this->cards->issueCards(
                    $servant,
                    'descargo',
                    $group->pluck('asset_id')->all(),
                    $group->pluck('observation', 'asset_id')->all(),
                    $nextCode,
                    'first_discharge_code',
                );

                $result['descargo'][] = ['servant' => $servant->name, 'codes' => $codes];
                $nextCode = $this->cards->incrementCode(end($codes));
            }

            if ($badCondition->isNotEmpty()) {
                $badCondition = $badCondition->sortBy(fn (PendingDischarge $p) => $p->asset->sicoin);
                $manager->loadMissing('position');

                $result['mal_estado'] = $this->cards->issueCards(
                    $manager,
                    'mal_estado',
                    $badCondition->pluck('asset_id')->all(),
                    $badCondition->pluck('observation', 'asset_id')->all(),
                    $firstBadConditionCode,
                    'first_bad_condition_code',
                );
            }

            // Descargo -> DISPONIBLE; si después hay tarjeta de mal estado -> EN MAL ESTADO
            $this->cards->recalculateStates($pending->pluck('asset_id')->all());

            PendingDischarge::whereIn('id', $pending->pluck('id'))->delete();

            return $result;
        });
    }
}
