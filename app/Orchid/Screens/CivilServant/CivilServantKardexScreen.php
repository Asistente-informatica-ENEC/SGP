<?php

namespace App\Orchid\Screens\CivilServant;

use App\Models\CivilServant;
use App\Models\Asset;
use App\Models\ResponsabilityCard;
use App\Models\Assignment;
use App\Orchid\Layouts\CivilServant\KardexAssetsListLayout;
use App\Orchid\Layouts\CivilServant\KardexBadConditionLayout;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Orchid\Screen\Actions\ModalToggle;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Screen;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;
use Orchid\Screen\Sight;
use Orchid\Screen\TD;
use Orchid\Screen\Fields\Group;
use Orchid\Support\Color;
use Illuminate\Support\Facades\DB;
use App\Services\PendingDischargeService;
use App\Services\ResponsabilityCardService;

class CivilServantKardexScreen extends Screen
{
    public $civilServant;

    public function query(CivilServant $civilServant): iterable
    {
        $civilServant->load('position');

        $search = request('search');

        $activeAssets = Asset::where('state', 'ASIGNADO')
            ->with(['latestAssignment.responsabilityCard', 'pendingDischarge'])
            ->whereHas('latestAssignment', function ($q) use ($civilServant) {
                $q->whereHas('responsabilityCard', function ($q2) use ($civilServant) {
                    $q2->where('civil_servant_id', $civilServant->id);
                });
            })
            ->when($search, function ($query, $search) {
                $query->where('sicoin', 'like', "%$search%");
            })
            ->get();

        $badConditionAssets = Asset::where('state', 'EN MAL ESTADO')
            ->with(['assignments' => function ($q) use ($civilServant) {
                $q->whereHas('responsabilityCard', function ($q2) use ($civilServant) {
                    $q2->where('civil_servant_id', $civilServant->id)
                       ->where('type', 'mal_estado');
                });
                $q->with('responsabilityCard');
            }])
            ->whereHas('assignments', function ($q) use ($civilServant) {
                $q->whereHas('responsabilityCard', function ($q2) use ($civilServant) {
                    $q2->where('civil_servant_id', $civilServant->id)
                       ->where('type', 'mal_estado');
                });
            })
            ->when($search, function ($query, $search) {
                $query->where('sicoin', 'like', "%$search%");
            })
            ->get();

        return [
            'civilServant'       => $civilServant,
            'activeAssets'       => $activeAssets,
            'badConditionAssets' => $badConditionAssets,
        ];
    }

    public function permission(): ?iterable
    {
        return ['sgp.civil_servants.view'];
    }

    public function name(): ?string
    {
        return 'Kardex de Activos - ' . $this->civilServant->name;
    }

    public function commandBar(): iterable
    {
        return [];
    }

    public function layout(): iterable
    {
        // Solo mostrar pestaña de mal estado si este funcionario tiene tarjetas de ese tipo
        $hasBadCondition = ResponsabilityCard::where('civil_servant_id', $this->civilServant->id)
            ->whereIn('type', \App\Services\ResponsabilityCardService::BAD_CONDITION_TYPES)
            ->exists();

        $tabs = [
            'Bienes Asignados' => KardexAssetsListLayout::class,
        ];

        if ($hasBadCondition) {
            $tabs['Bienes en Mal Estado'] = KardexBadConditionLayout::class;
        }

        return [
            Layout::legend('civilServant', [
                Sight::make('name', 'Funcionario'),
                Sight::make('nit', 'NIT'),
                Sight::make('unit', 'Unidad'),
                Sight::make('position.name', 'Cargo'),
            ])->title('Información del Funcionario'),

            Layout::rows([
                Group::make([
                    Input::make('search')
                        ->type('text')
                        ->value(request('search'))
                        ->title('Buscador de Bienes')
                        ->placeholder('Buscar por código SICOIN...')
                        ->help('Ingrese un SICOIN y pulse Filtrar.'),

                    \Orchid\Screen\Actions\Button::make('Filtrar')
                        ->icon('bs.search')
                        ->method('handleFilter')
                        ->type(Color::PRIMARY),

                    \Orchid\Screen\Actions\Button::make('Limpiar')
                        ->icon('bs.x-circle')
                        ->method('clearFilter')
                        ->type(Color::SECONDARY),
                ])->alignEnd(),
            ]),

            // Si solo hay una pestaña, mostramos la tabla directamente sin tabs
            $hasBadCondition
                ? Layout::tabs($tabs)
                : KardexAssetsListLayout::class,

            // Modal para descargo normal (botón rojo)
            Layout::modal('dischargeModal', [
                Layout::rows([
                    Input::make('discharge_asset_id')->type('hidden'),
                    Input::make('observation')
                        ->title('Motivo de Descarga')
                        ->placeholder('Ej. Devolución por fin de labores, traslado, etc.')
                        ->required()
                        ->maxlength(100),
                ]),
            ])->async('asyncDischargeData')
              ->title('Preparar descargo a disponible')
              ->applyButton('Preparar descargo'),

            // Modal para descargo por mal estado (botón amarillo)
            Layout::modal('dischargeBadConditionModal', [
                Layout::rows([
                    Input::make('discharge_asset_id')->type('hidden'),
                    Input::make('observation')
                        ->title('Motivo de Descarga por Mal Estado')
                        ->placeholder('Ej. Equipo dañado, deterioro por uso, etc.')
                        ->required()
                        ->maxlength(100)
                        ->help('Queda como descargo pendiente. Cuando el encargado genere las tarjetas, el bien se descarga de este funcionario y pasa a una tarjeta de mal estado del encargado vigente.'),
                ]),
            ])->async('asyncDischargeData')
              ->title('Preparar descargo por mal estado')
              ->applyButton('Preparar descargo'),
        ];
    }

    public function asyncDischargeData(Asset $asset): array
    {
        return [
            'discharge_asset_id' => $asset->id,
        ];
    }

    /**
     * Prepara un descargo a disponible. La tarjeta la genera el encargado
     * desde "Descargos pendientes".
     */
    public function dischargeAsset(CivilServant $civilServant, Request $request, PendingDischargeService $discharges)
    {
        return $this->prepare($civilServant, $request, $discharges, 'descargo');
    }

    /**
     * Prepara un descargo por mal estado. Al generar las tarjetas, el bien pasa
     * a una tarjeta de mal estado del encargado vigente.
     */
    public function dischargeAssetBadCondition(CivilServant $civilServant, Request $request, PendingDischargeService $discharges)
    {
        return $this->prepare($civilServant, $request, $discharges, 'mal_estado');
    }

    private function prepare(CivilServant $civilServant, Request $request, PendingDischargeService $discharges, string $type)
    {
        $request->validate([
            'discharge_asset_id' => 'required|exists:assets,id',
            'observation' => 'required|string|max:100',
        ]);

        $discharges->request(
            [(int) $request->input('discharge_asset_id')],
            $type,
            $request->input('observation'),
            $request->user(),
            $civilServant->id,
            'observation',
        );

        $label = $type === 'mal_estado' ? 'por mal estado' : 'a disponible';
        Toast::info("Descargo {$label} preparado. El bien sigue asignado hasta que el encargado de activos fijos genere la tarjeta.");

        return redirect()->route('platform.civil_servant.kardex', $civilServant->id);
    }

    public function handleFilter(CivilServant $civilServant, Request $request)
    {
        return redirect()->route('platform.civil_servant.kardex', [
            'civilServant' => $civilServant->id,
            'search' => $request->input('search')
        ]);
    }

    public function clearFilter(CivilServant $civilServant)
    {
        return redirect()->route('platform.civil_servant.kardex', $civilServant->id);
    }
}
