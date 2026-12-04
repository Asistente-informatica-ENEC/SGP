<?php

namespace App\Orchid\Screens\ResponsabilityCard;

use App\Models\ResponsabilityCard;
use App\Orchid\Layouts\ResponsabilityCard\ResponsabilityCardDetailsLayout;
use Orchid\Support\Facades\Layout;
use App\Orchid\Layouts\ResponsabilityCard\ResponsabilityCardListLayout;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Screen;
use Illuminate\Http\Request;
use Orchid\Support\Facades\Alert;
use App\Exports\ResponsabilityCardExport;
use App\Services\ResponsabilityCardService;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\Group;
use Orchid\Support\Color;
class ResponsabilityCardListScreen extends Screen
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
            'responsabilityCards' => ResponsabilityCard::with('civilServant')
                ->whereNotIn('type', \App\Services\ResponsabilityCardService::BAD_CONDITION_TYPES)
                ->when($search, function ($query, $search) {
                    $query->where(function($q) use ($search) {
                        $q->where('assignment_code', 'like', "%$search%")
                          ->orWhere('assign_name', 'like', "%$search%")
                          ->orWhere('role', 'like', "%$search%");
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
        return 'Tarjetas de Responsabilidad';
    }

    /**
     * The screen's action buttons.
     *
     * @return \Orchid\Screen\Action[]
     */
    public function commandBar(): iterable
    {
        return [
            Link::make('Crear Nueva')
                ->icon('bs.plus-circle')
                ->route('platform.responsability_card.create')
                ->canSee((bool) auth()->user()?->hasAccess('sgp.responsability_cards.create')),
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
                        ->title('Buscador de Tarjetas')
                        ->placeholder('Buscar por funcionario, número de tarjeta o puesto...')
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

            ResponsabilityCardListLayout::class,

            Layout::modal('modalResponsabilityCard', [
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
                ResponsabilityCardDetailsLayout::class,
            ])
                ->title('Detalles de la Tarjeta de Responsabilidad')
                ->async('asyncGetResponsabilityCard')
                ->withoutApplyButton()
                ->size('modal-xl'),
        ];
    }

    public function handleFilter(Request $request)
    {
        return redirect()->route('platform.responsability_card.list', array_filter($request->only(['search'])));
    }

    public function clearFilter()
    {
        return redirect()->route('platform.responsability_card.list');
    }

    /**
     * @param ResponsabilityCard $card
     *
     * @return array
     */
    public function asyncGetResponsabilityCard(ResponsabilityCard $card): iterable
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
        return ['sgp.responsability_cards.view'];
    }

    /**
     * @param ResponsabilityCard $card
     */
    public function exportPdf(ResponsabilityCard $card, ResponsabilityCardService $cards)
    {
        return $cards->pdf($card)->stream('Tarjeta_Responsabilidad_' . $card->assignment_code . '.pdf');
    }

    public function remove(Request $request, ResponsabilityCardService $cards): void
    {
        abort_unless($request->user()?->hasAccess('sgp.responsability_cards.delete'), 403);

        try {
            $cards->delete(ResponsabilityCard::findOrFail($request->get('id')));
        } catch (\Illuminate\Validation\ValidationException $e) {
            Alert::error($e->validator->errors()->first());

            return;
        }

        Alert::info('La tarjeta ha sido eliminada. Los bienes que tenía vigentes volvieron a su estado anterior.');
    }
}
