<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Assignment;
use App\Models\CivilServant;
use App\Models\ResponsabilityCard;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reglas comunes de las tarjetas de responsabilidad:
 * numeración, guardado, eliminación, estado de los bienes y PDF.
 */
class ResponsabilityCardService
{
    /**
     * Estado que corresponde a un bien según el tipo de su movimiento vigente.
     */
    public const STATE_BY_TYPE = [
        'asignacion' => 'ASIGNADO',
        'descargo'   => 'DISPONIBLE',
        'mal_estado' => 'EN MAL ESTADO',
    ];

    /**
     * Estados que se derivan de las tarjetas. Los demás (DE BAJA, SUSTRAÍDO)
     * se asignan a mano y las tarjetas no los modifican.
     */
    public const CARD_CONTROLLED_STATES = ['DISPONIBLE', 'ASIGNADO', 'EN MAL ESTADO'];

    /**
     * Tamaño de la hoja de la tarjeta (8.5 x 13 pulgadas, en puntos).
     */
    public const PAPER = [0, 0, 612, 936];

    /**
     * Tope de bienes por hoja para acotar la medición. Con descripciones de
     * una sola línea caben 22, así que nunca se alcanza.
     */
    private const MAX_ASSETS_PER_SHEET = 30;

    /**
     * Primer tamaño de hoja que se prueba al repartir (lo habitual con
     * descripciones de una o dos líneas).
     */
    private const FIRST_SHEET_GUESS = 12;

    /**
     * Tipos que comparten numeración: asignación y descargo usan la misma
     * secuencia; mal estado lleva una secuencia propia.
     */
    public static function sequenceTypes(string $type): array
    {
        return in_array($type, ['asignacion', 'descargo'], true)
            ? ['asignacion', 'descargo']
            : [$type];
    }

    public function codeTaken(string $type, string $code, ?int $ignoreCardId = null): bool
    {
        return ResponsabilityCard::whereIn('type', self::sequenceTypes($type))
            ->where('assignment_code', $code)
            ->when($ignoreCardId, fn ($query) => $query->where('id', '!=', $ignoreCardId))
            ->exists();
    }

    /**
     * Siguiente número libre dentro de la secuencia del tipo indicado.
     */
    public function nextCode(string $type): string
    {
        $last = ResponsabilityCard::whereIn('type', self::sequenceTypes($type))
            ->orderByDesc('id')
            ->value('assignment_code');

        $code = $last ? $this->incrementCode($last) : '1';

        while ($this->codeTaken($type, $code)) {
            $code = $this->incrementCode($code);
        }

        return $code;
    }

    public function incrementCode(string $code): string
    {
        $code = trim($code);

        if (ctype_digit($code)) {
            return (string) ((int) $code + 1);
        }

        $code++; // Incremento alfanumérico de PHP (ej. A9 -> B0)

        return (string) $code;
    }

    /**
     * Crea o edita una tarjeta de asignación o de mal estado desde el formulario.
     * Si los bienes no caben en una hoja, crea tarjetas adicionales con los
     * números siguientes. Devuelve los números de todas las tarjetas guardadas.
     *
     * Al editar, los bienes que se mantienen conservan su movimiento (no se
     * "reclaman" bienes que ya pasaron a otra tarjeta), los que se quitan
     * recuperan el estado de su movimiento anterior y los nuevos deben estar
     * DISPONIBLES.
     */
    public function save(ResponsabilityCard $card, array $data, array $assetIds, array $observations, string $type): array
    {
        return DB::transaction(function () use ($card, $data, $assetIds, $observations, $type) {
            $type = $card->exists ? $card->type : $type;
            $code = trim((string) ($data['assignment_code'] ?? ''));

            if ($this->codeTaken($type, $code, $card->id)) {
                throw ValidationException::withMessages([
                    'responsabilityCard.assignment_code' => 'Este número de tarjeta ya está registrado en otra tarjeta de la misma secuencia.',
                ]);
            }

            $servant = CivilServant::with('position')->findOrFail($data['civil_servant_id']);
            $assetIds = array_values(array_unique(array_map('intval', $assetIds)));

            $current = $card->exists
                ? $card->assignments()->get()->keyBy('asset_id')
                : collect();

            $added = array_values(array_diff($assetIds, $current->keys()->all()));
            $removed = array_values(array_diff($current->keys()->all(), $assetIds));

            $this->ensureAssetsCanBeAdded($type, $added);
            $this->ensureNotPending($removed, 'assets');

            if ($removed) {
                $held = $this->assetsHeldBy($card->id, $removed);
                Assignment::where('responsability_card_id', $card->id)
                    ->whereIn('asset_id', $removed)
                    ->delete();
                $this->recalculateStates($held);
            }

            $codes = [];

            foreach ($this->paginateAssets($assetIds, $observations) as $page => $pageAssetIds) {
                if ($page === 0) {
                    $target = $card;
                } else {
                    $target = new ResponsabilityCard();
                    $code = $this->incrementCode($code);

                    if ($this->codeTaken($type, $code)) {
                        throw ValidationException::withMessages([
                            'responsabilityCard.assignment_code' => "Los bienes no caben en una sola hoja y la tarjeta siguiente ({$code}) ya existe. Seleccione menos bienes o use un número con correlativos libres.",
                        ]);
                    }
                }

                $target->fill(Arr::except($data, ['type', 'assignment_code']));
                $target->assignment_code = $code;
                $target->assign_name = $servant->name;
                $target->role = $servant->position?->name ?? 'Sin Puesto';
                $target->type = $type;
                $target->save();

                $codes[] = $code;

                foreach ($pageAssetIds as $assetId) {
                    $observation = $observations[$assetId] ?? null;
                    $existing = $current->get($assetId);

                    if ($existing) {
                        $existing->update([
                            'responsability_card_id' => $target->id,
                            'observation' => $observation,
                            'date' => $target->assign_date,
                        ]);
                        continue;
                    }

                    Assignment::create([
                        'responsability_card_id' => $target->id,
                        'asset_id' => $assetId,
                        'date' => $target->assign_date,
                        'observation' => $observation,
                    ]);

                    Asset::whereKey($assetId)->update(['state' => self::STATE_BY_TYPE[$type]]);
                }
            }

            return $codes;
        });
    }

    /**
     * Elimina una tarjeta. Solo cambia el estado de los bienes para los que
     * esta tarjeta era el movimiento vigente; esos bienes vuelven al estado
     * de su movimiento anterior.
     */
    public function delete(ResponsabilityCard $card): void
    {
        DB::transaction(function () use ($card) {
            $assetIds = $card->assignments()->pluck('asset_id')->all();
            $held = $this->assetsHeldBy($card->id, $assetIds);

            $this->ensureNotPending($held, 'card');

            $card->assignments()->delete();
            $card->delete();

            $this->recalculateStates($held);
        });
    }

    /**
     * Bienes (de la lista dada) cuyo movimiento más reciente está en esta tarjeta.
     */
    public function assetsHeldBy(?int $cardId, array $assetIds): array
    {
        if (!$cardId || !$assetIds) {
            return [];
        }

        $latestIds = Assignment::whereIn('asset_id', $assetIds)
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy('asset_id')
            ->pluck('latest_id');

        return Assignment::whereIn('id', $latestIds)
            ->where('responsability_card_id', $cardId)
            ->pluck('asset_id')
            ->all();
    }

    /**
     * Ajusta el estado de cada bien según su movimiento más reciente.
     * No toca bienes con estados manuales (DE BAJA, SUSTRAÍDO).
     */
    public function recalculateStates(array $assetIds): void
    {
        if (!$assetIds) {
            return;
        }

        foreach (Asset::whereIn('id', $assetIds)->get() as $asset) {
            if (!in_array($asset->state, self::CARD_CONTROLLED_STATES, true)) {
                continue;
            }

            $latestType = Assignment::where('asset_id', $asset->id)
                ->orderByDesc('id')
                ->first()
                ?->responsabilityCard
                ?->type;

            $state = self::STATE_BY_TYPE[$latestType] ?? 'DISPONIBLE';

            if ($asset->state !== $state) {
                $asset->update(['state' => $state]);
            }
        }
    }

    /**
     * Comprueba que un bien está asignado actualmente al funcionario indicado.
     */
    public function isCurrentlyAssignedTo(Asset $asset, int $civilServantId): bool
    {
        $card = $asset->latestAssignment?->responsabilityCard;

        return $asset->state === 'ASIGNADO'
            && $card
            && $card->type === 'asignacion'
            && (int) $card->civil_servant_id === $civilServantId;
    }

    /**
     * Genera el PDF de una tarjeta con sus totales "vienen / van".
     */
    public function pdf(ResponsabilityCard $card)
    {
        return Pdf::loadView('pdf.responsability_card', $this->pdfData($card))
            ->setPaper(self::PAPER, 'landscape');
    }

    /**
     * Datos de la vista de la tarjeta: vienen/van, montos y el encargado vigente que firma.
     */
    public function pdfData(ResponsabilityCard $card): array
    {
        $card->load(['civilServant.position', 'assignments.asset']);

        $isBadCondition = $card->type === 'mal_estado';
        $chainTypes = $isBadCondition ? ['mal_estado'] : ['asignacion', 'descargo'];

        $vienenCard = ResponsabilityCard::where('civil_servant_id', $card->civil_servant_id)
            ->whereIn('type', $chainTypes)
            ->where('id', '<', $card->id)
            ->orderByDesc('id')
            ->first();

        $vanCard = ResponsabilityCard::where('civil_servant_id', $card->civil_servant_id)
            ->whereIn('type', $chainTypes)
            ->where('id', '>', $card->id)
            ->orderBy('id')
            ->first();

        $vienenAmount = Assignment::whereHas('responsabilityCard', function ($query) use ($card, $chainTypes) {
            $query->where('civil_servant_id', $card->civil_servant_id)
                ->whereIn('type', $chainTypes)
                ->where('id', '<', $card->id);
        })->with(['asset', 'responsabilityCard'])->get()->sum(function ($assignment) {
            $value = (float) optional($assignment->asset)->value;

            return $assignment->responsabilityCard->type === 'descargo' ? -$value : $value;
        });

        $cardAmount = $card->assignments->sum(fn ($assignment) => (float) optional($assignment->asset)->value);

        $data = [
            'card' => $card,
            'vienen' => $vienenCard ? 'TARJETA No. ' . $vienenCard->assignment_code : '...............',
            'van' => $vanCard ? 'TARJETA No. ' . $vanCard->assignment_code : '...............',
            'vienenAmount' => $vienenAmount,
            'vanAmount' => $card->type === 'descargo' ? $vienenAmount - $cardAmount : $vienenAmount + $cardAmount,
            'manager' => app(FixedAssetsManager::class)->current(),
        ];

        if ($isBadCondition) {
            $data['overrideUnit'] = 'Bienes en mal estado';
        }

        return $data;
    }

    /**
     * Un bien con descargo pendiente no se mueve hasta que se genere su tarjeta
     * o se cancele el pendiente.
     */
    public function ensureNotPending(array $assetIds, string $errorKey): void
    {
        if (!$assetIds) {
            return;
        }

        $sicoins = Asset::whereIn('id', $assetIds)->whereHas('pendingDischarge')->pluck('sicoin');

        if ($sicoins->isNotEmpty()) {
            throw ValidationException::withMessages([
                $errorKey => 'Estos bienes tienen un descargo pendiente; genere su tarjeta o cancele el pendiente en "Descargos pendientes" antes de modificarlos: '
                    . $sicoins->implode(', ') . '.',
            ]);
        }
    }

    private function ensureAssetsCanBeAdded(string $type, array $assetIds): void
    {
        if (!$assetIds) {
            return;
        }

        if ($type === 'descargo') {
            throw ValidationException::withMessages([
                'assets' => 'No se pueden agregar bienes a una constancia de descargo. Use la opción de descargo desde Bienes o desde el Kardex del funcionario.',
            ]);
        }

        $assets = Asset::whereIn('id', $assetIds)->get(['id', 'sicoin', 'state']);

        if ($assets->count() !== count($assetIds)) {
            throw ValidationException::withMessages([
                'assets' => 'Uno o más bienes seleccionados no existen.',
            ]);
        }

        $unavailable = $assets->where('state', '!=', 'DISPONIBLE')->pluck('sicoin');

        if ($unavailable->isNotEmpty()) {
            throw ValidationException::withMessages([
                'assets' => 'Estos bienes no están disponibles y no se pueden agregar: ' . $unavailable->implode(', ') . '.',
            ]);
        }
    }

    /**
     * Emite tarjetas nuevas (descargo o mal estado) para un funcionario con los
     * bienes indicados, una por hoja. La primera lleva $firstCode (escrito a mano
     * por el encargado) y las siguientes los números consecutivos. No cambia el
     * estado de los bienes: eso lo decide quien llama.
     *
     * @return string[] Números de las tarjetas emitidas
     *
     * @throws ValidationException si alguno de los números ya existe en la secuencia
     */
    public function issueCards(CivilServant $servant, string $type, array $assetIds, array $observations, string $firstCode, string $errorKey = 'assignment_code'): array
    {
        $codes = [];
        $code = trim($firstCode);

        foreach ($this->paginateAssets($assetIds, $observations) as $pageAssetIds) {
            if (!$pageAssetIds) {
                continue;
            }

            if ($codes) {
                $code = $this->incrementCode($code);
            }

            if ($this->codeTaken($type, $code)) {
                $label = $type === 'mal_estado' ? 'de mal estado' : 'de asignación o descargo';

                throw ValidationException::withMessages([
                    $errorKey => "La tarjeta {$label} No. {$code} ya existe. Escriba un número inicial con correlativos libres.",
                ]);
            }

            $card = ResponsabilityCard::create([
                'civil_servant_id' => $servant->id,
                'assign_name' => $servant->name,
                'role' => $servant->position?->name ?? 'Sin Puesto',
                'assignment_code' => $code,
                'type' => $type,
                'assign_date' => now(),
                'update_date' => now(),
            ]);

            foreach ($pageAssetIds as $assetId) {
                Assignment::create([
                    'responsability_card_id' => $card->id,
                    'asset_id' => $assetId,
                    'observation' => $observations[$assetId] ?? '',
                    'date' => now(),
                ]);
            }

            $codes[] = $card->assignment_code;
        }

        return $codes;
    }

    /**
     * Reparte los bienes en hojas. En lugar de estimar por cantidad de letras,
     * mide con la plantilla PDF real: cada hoja se llena con todos los bienes
     * que caben sin pasar a una segunda página. Un bien que por sí solo no cabe
     * va en su propia hoja. Siempre devuelve al menos una hoja (aunque esté vacía).
     *
     * @return array<int, array<int>>
     */
    public function paginateAssets(array $assetIds, array $observations = []): array
    {
        $assets = Asset::whereIn('id', $assetIds)->get()->keyBy('id');
        $ids = array_values(array_filter(array_map('intval', $assetIds), fn ($id) => $assets->has($id)));

        if (!$ids) {
            return [[]];
        }

        $fits = fn (int $start, int $count) => $this->fitsOnOneSheet(array_slice($ids, $start, $count), $assets, $observations);

        $pages = [];
        $start = 0;
        $total = count($ids);
        $previous = self::FIRST_SHEET_GUESS;

        while ($start < $total) {
            $limit = min($total - $start, self::MAX_ASSETS_PER_SHEET);

            // Mayor cantidad que cabe, buscada en [low, high]. Un bien siempre se acepta.
            $low = 1;
            $high = $limit;

            // Se empieza probando el tamaño de la hoja anterior: en lotes parecidos
            // basta con confirmar que cabe y que uno más ya no.
            $guess = min($previous, $limit);
            if ($guess > 1) {
                if ($fits($start, $guess)) {
                    $low = $guess;
                } else {
                    $high = $guess - 1;
                }
            }
            if ($low === $guess && $low < $high) {
                if ($fits($start, $low + 1)) {
                    $low++;
                } else {
                    $high = $low;
                }
            }

            while ($low < $high) {
                $mid = intdiv($low + $high + 1, 2);

                if ($fits($start, $mid)) {
                    $low = $mid;
                } else {
                    $high = $mid - 1;
                }
            }

            $pages[] = array_slice($ids, $start, $low);
            $start += $low;
            $previous = $low;
        }

        return $pages;
    }

    /**
     * Genera en memoria una tarjeta de prueba con estos bienes y comprueba que
     * ocupa una sola página. El encabezado usa valores de relleno: no afecta
     * al alto de la tabla porque va fijo en el margen superior.
     */
    private function fitsOnOneSheet(array $assetIds, $assets, array $observations): bool
    {
        $servant = new CivilServant(['name' => 'X', 'nit' => 'X', 'unit' => 'X']);
        $servant->setRelation('position', null);

        $card = new ResponsabilityCard(['assignment_code' => '000', 'type' => 'asignacion']);
        $card->setRelation('civilServant', $servant);
        $card->setRelation('assignments', collect($assetIds)->map(function ($assetId) use ($assets, $observations) {
            $assignment = new Assignment(['date' => now(), 'observation' => $observations[$assetId] ?? null]);
            $assignment->setRelation('asset', $assets[$assetId]);

            return $assignment;
        }));

        $pdf = Pdf::loadView('pdf.responsability_card', [
            'card' => $card,
            'vienen' => 'TARJETA No. 000000',
            'van' => 'TARJETA No. 000000',
            'vienenAmount' => 99999999.99,
            'vanAmount' => 99999999.99,
        ])->setPaper(self::PAPER, 'landscape');

        $pdf->render();

        return $pdf->getDomPDF()->getCanvas()->get_page_count() === 1;
    }
}
