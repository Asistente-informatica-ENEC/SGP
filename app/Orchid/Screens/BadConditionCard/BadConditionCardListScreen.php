<?php

namespace App\Orchid\Screens\BadConditionCard;

use App\Models\ResponsabilityCard;
use App\Orchid\Layouts\BadConditionCard\BadConditionCardDetailsLayout;
use Orchid\Support\Facades\Layout;
use App\Orchid\Layouts\BadConditionCard\BadConditionCardListLayout;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Screen;
use Illuminate\Http\Request;
use Orchid\Support\Facades\Alert;
use App\Exports\ResponsabilityCardExport;
use App\Services\ResponsabilityCardService;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\TextArea;
use App\Services\PendingDischargeService;
use Orchid\Screen\Fields\Group;
use Orchid\Support\Color;
use App\Models\Asset;
use App\Orchid\Layouts\Asset\AssetHistoryLayout;
use App\Orchid\Layouts\BadConditionCard\BadConditionAssetListLayout;

class BadConditionCardListScreen extends Screen
{
    /**
     * Fetch data to be displayed on the screen.
     *
     * @return array
     */
    public function query(): iterable
    {
        $search = request('search');

        return [
            'badConditionCards' => ResponsabilityCard::with('civilServant')
                ->whereIn('type', ResponsabilityCardService::BAD_CONDITION_TYPES)
                ->when($search, function ($query, $search) {
                    $query->where(function($q) use ($search) {
                        $q->where('assignment_code', 'like', "%$search%")
                          ->orWhere('assign_name', 'like', "%$search%")
                          ->orWhere('role', 'like', "%$search%");
                    });
                })
                ->filters()
                ->defaultSort('id', 'desc')
                ->paginate(),
            
            'badConditionAssets' => Asset::with(['latestAssignment.responsabilityCard.civilServant', 'pendingDischarge'])
                ->where('state', 'EN MAL ESTADO')
                ->when($search, function ($query, $search) {
                    $query->where(function($q) use ($search) {
                        $q->where('sicoin', 'like', "%$search%")
                          ->orWhere('description', 'like', "%$search%");
                    });
                })
                ->filters()
                ->defaultSort('id', 'desc')
                ->paginate()
        ];
    }

    /**
     * The name of the screen displayed in the header.
     *
     * @return string|null
     */
    public function name(): ?string
    {
        return 'Bienes en Mal Estado';
    }

    /**
     * The screen's action buttons.
     *
     * @return \Orchid\Screen\Action[]
     */
    public function commandBar(): iterable
    {
        return [
            Link::make('Crear Nueva Tarjeta')
                ->icon('bs.plus-circle')
                ->route('platform.bad_condition_card.create'),
        ];
    }

    /**
     * The screen's layout elements.
     *
     * @return \Orchid\Screen\Layout[]|string[]
     */
    public function layout(): iterable
    {
        return [
            Layout::rows([
                Group::make([
                    Input::make('search')
                        ->type('text')
                        ->value(request('search'))
                        ->title('Buscador General')
                        ->placeholder('Buscar por tarjeta, funcionario, SICOIN o descripción...')
                        ->help('Ingrese un término y pulse Filtrar.'),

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

            Layout::tabs([
                'Tarjetas de Mal Estado' => BadConditionCardListLayout::class,
                'Listado Individual de Bienes' => [
                    BadConditionAssetListLayout::class,
                    Layout::rows([
                        TextArea::make('exit_observation')
                            ->title('Salida del inventario de mal estado')
                            ->placeholder('Ej. Reparado por soporte técnico / Dictamen de baja No. ...')
                            ->rows(2)
                            ->maxlength(500)
                            ->help('Marque los bienes, escriba la observación y elija el motivo. Quedan como salida pendiente hasta que genere la tarjeta en "Descargos pendientes".'),

                        Group::make([
                            \Orchid\Screen\Actions\Button::make('Preparar salida: reparado')
                                ->icon('bs.tools')
                                ->method('prepareExit', ['reason' => 'reparado'])
                                ->type(Color::SUCCESS),

                            \Orchid\Screen\Actions\Button::make('Preparar salida: baja')
                                ->icon('bs.archive')
                                ->method('prepareExit', ['reason' => 'baja'])
                                ->confirm('Los bienes marcados quedarán como salida pendiente por baja. Al generar la tarjeta pasarán a estado DE BAJA.')
                                ->type(Color::DARK),
                        ])->autoWidth(),
                    ]),
                ],
            ]),

            Layout::modal('modalBadConditionCard', [
                Layout::rows([
                    \Orchid\Screen\Actions\Button::make('Exportar Tarjeta (Excel)')
                        ->icon('bs.file-earmark-excel')
                        ->method('exportExcel')
                        ->parameters([
                            'card' => request('card'),
                        ])
                        ->rawClick()
                        ->canSee(request()->has('card')),

                    \Orchid\Screen\Actions\Button::make('Exportar PDF')
                        ->icon('bs.file-earmark-pdf')
                        ->method('exportPdf')
                        ->parameters([
                            'card' => request('card'),
                        ])
                        ->rawClick()
                        ->canSee(request()->has('card'))
                        ->set('formtarget', '_blank'),
                ]),
                BadConditionCardDetailsLayout::class,
            ])
                ->title('Detalles de la Tarjeta de Mal Estado')
                ->async('asyncGetBadConditionCard')
                ->withoutApplyButton()
                ->size('modal-xl'),

            Layout::modal('assetHistoryModal', [
                AssetHistoryLayout::class
            ])->async('asyncGetAssetHistory')
              ->withoutApplyButton()
              ->size('modal-lg'),
        ];
    }

    public function asyncGetAssetHistory(Asset $asset): array
    {
        return [
            'view_asset' => $asset,
            'assetHistory' => $asset->assignments()
                ->with('responsabilityCard.civilServant')
                ->orderBy('date', 'desc')
                ->get(),
        ];
    }

    public function handleFilter(Request $request)
    {
        return redirect()->route('platform.bad_condition_card.list', array_filter($request->only(['search'])));
    }

    public function clearFilter()
    {
        return redirect()->route('platform.bad_condition_card.list');
    }

    /**
     * @param ResponsabilityCard $card
     *
     * @return array
     */
    public function asyncGetBadConditionCard(ResponsabilityCard $card): iterable
    {
        return [
            'cardAssignments' => $card->assignments()->with('asset')->get(),
        ];
    }

    /**
     * @param ResponsabilityCard $card
     *
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function exportExcel(ResponsabilityCard $card)
    {
        return (new ResponsabilityCardExport($card))->download();
    }

    public function permission(): ?iterable
    {
        return ['sgp.bad_condition.view'];
    }

    /**
     * @param ResponsabilityCard $card
     */
    public function exportPdf(ResponsabilityCard $card, ResponsabilityCardService $cards)
    {
        return $cards->pdf($card)->stream('Tarjeta_Responsabilidad_' . $card->assignment_code . '.pdf');
    }

    /**
     * Prepara la salida de bienes del inventario de mal estado (reparado o baja).
     * La tarjeta de salida se genera en "Descargos pendientes".
     */
    public function prepareExit(Request $request, PendingDischargeService $discharges)
    {
        try {
            $request->validate([
                'reason' => 'required|in:reparado,baja',
                'exit_asset_ids' => 'required|array|min:1',
                'exit_asset_ids.*' => 'integer|exists:assets,id',
                'exit_observation' => 'required|string|max:500',
            ], [
                'exit_asset_ids.required' => 'Marque al menos un bien.',
                'exit_observation.required' => 'Escriba la observación de la salida.',
            ]);

            $created = $discharges->request(
                $request->input('exit_asset_ids'),
                $request->input('reason'),
                $request->input('exit_observation'),
                $request->user(),
                null,
                'exit_observation',
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            Alert::error($e->validator->errors()->first());

            return redirect()->route('platform.bad_condition_card.list');
        }

        $label = $request->input('reason') === 'baja' ? 'por baja' : 'por reparación';
        Alert::success("Se prepararon {$created->count()} salida(s) {$label}. Genere la tarjeta en \"Descargos pendientes\".");

        return redirect()->route('platform.bad_condition_card.list');
    }

    public function remove(Request $request, ResponsabilityCardService $cards): void
    {
        try {
            $cards->delete(ResponsabilityCard::findOrFail($request->get('id')));
        } catch (\Illuminate\Validation\ValidationException $e) {
            Alert::error($e->validator->errors()->first());

            return;
        }

        Alert::info('La tarjeta de mal estado ha sido eliminada. Los bienes que tenía vigentes volvieron a su estado anterior.');
    }
}
