<?php

namespace App\Orchid\Screens\PendingDischarge;

use App\Models\PendingDischarge;
use App\Orchid\Layouts\PendingDischarge\PendingDischargeListLayout;
use App\Services\PendingDischargeService;
use App\Services\ResponsabilityCardService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Fields\Group;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Screen;
use Orchid\Support\Color;
use Orchid\Support\Facades\Alert;
use Orchid\Support\Facades\Layout;

/**
 * Bandeja del encargado: genera las tarjetas de los descargos preparados.
 * Solo el número de la primera tarjeta de cada secuencia se escribe a mano;
 * el reparto en hojas y los números siguientes son automáticos.
 */
class PendingDischargeListScreen extends Screen
{
    public $pending;

    public $hasBadCondition = false;

    public $hasDischarges = false;

    public $suggestedDischarge;

    public $suggestedBadCondition;

    public function permission(): ?iterable
    {
        return ['sgp.discharges.issue'];
    }

    public function name(): ?string
    {
        return 'Descargos pendientes';
    }

    public function description(): ?string
    {
        return 'Bienes con descargo preparado. Escriba el número de la primera tarjeta y genere las tarjetas; las siguientes toman los números consecutivos.';
    }

    public function query(ResponsabilityCardService $cards): iterable
    {
        $pending = PendingDischarge::with(['asset', 'civilServant', 'requester'])
            ->get()
            ->sortBy(fn (PendingDischarge $p) => [$p->civilServant->name, $p->asset->sicoin])
            ->values();

        return [
            'pending' => $pending,
            'hasDischarges' => $pending->contains(fn (PendingDischarge $p) => !$p->isExit()),
            // Ingresos a mal estado y salidas (reparado o baja) usan la numeración de mal estado
            'hasBadCondition' => $pending->contains(fn (PendingDischarge $p) => $p->type === 'mal_estado' || $p->isExit()),
            'suggestedDischarge' => $cards->nextCode('descargo'),
            'suggestedBadCondition' => $cards->nextCode('mal_estado'),
        ];
    }

    public function commandBar(): iterable
    {
        $hasPending = $this->pending->isNotEmpty();

        return [
            Button::make('Cancelar seleccionados')
                ->icon('bs.x-circle')
                ->method('cancel')
                ->confirm('Los bienes seleccionados dejarán de estar pendientes de descargo y seguirán asignados como estaban.')
                ->canSee($hasPending),

            Button::make('Generar tarjetas')
                ->icon('bs.card-checklist')
                ->type(Color::PRIMARY)
                ->method('issue')
                ->confirm('Se generarán las tarjetas de los descargos seleccionados con los números indicados y los bienes cambiarán de estado.')
                ->canSee($hasPending),
        ];
    }

    public function layout(): iterable
    {
        $suggestedDischarge = $this->suggestedDischarge;
        $suggestedBadCondition = $this->suggestedBadCondition;

        return [
            Layout::rows([
                Group::make([
                    Input::make('first_discharge_code')
                        ->title('Número de la primera tarjeta de descargo')
                        ->placeholder('Sugerido: ' . $suggestedDischarge)
                        ->help("Siguiente número disponible para asignación y descargo: <strong>{$suggestedDischarge}</strong>. Escríbalo para confirmarlo contra el formulario físico.")
                        ->canSee((bool) $this->hasDischarges),

                    Input::make('first_bad_condition_code')
                        ->title('Número de la primera tarjeta de mal estado')
                        ->placeholder('Sugerido: ' . $suggestedBadCondition)
                        ->help("Siguiente número disponible para bienes en mal estado (ingresos y salidas): <strong>{$suggestedBadCondition}</strong>.")
                        ->canSee((bool) $this->hasBadCondition),
                ]),
            ])->canSee($this->pending->isNotEmpty()),

            PendingDischargeListLayout::class,
        ];
    }

    public function issue(Request $request, PendingDischargeService $discharges)
    {
        try {
            $result = $discharges->issue(
                (array) $request->input('pending_ids', []),
                $request->input('first_discharge_code'),
                $request->input('first_bad_condition_code'),
            );
        } catch (ValidationException $e) {
            // Los errores que no son de un campo se muestran como aviso general
            if ($message = $e->validator->errors()->first('pending_ids')) {
                Alert::error($message);
            }

            throw $e;
        }

        $parts = array_map(
            fn ($group) => 'Descargo No. ' . implode(', ', $group['codes']) . ' para ' . $group['servant'],
            $result['descargo'],
        );

        if ($result['mal_estado']) {
            $parts[] = 'Mal estado No. ' . implode(', ', $result['mal_estado']) . ' para ' . $result['manager'];
        }

        foreach ($result['salida'] as $group) {
            $parts[] = 'Salida de mal estado No. ' . implode(', ', $group['codes']) . ' de ' . $group['servant'];
        }

        Alert::success('Tarjetas generadas: ' . implode('; ', $parts) . '.');

        return redirect()->route('platform.pending_discharge.list');
    }

    public function cancel(Request $request, PendingDischargeService $discharges)
    {
        $count = $discharges->cancel((array) $request->input('pending_ids', []));

        Alert::info("Se cancelaron {$count} descargo(s) pendiente(s). Los bienes siguen asignados.");

        return redirect()->route('platform.pending_discharge.list');
    }
}
