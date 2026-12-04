<?php

namespace App\Orchid\Screens\ResponsabilityCard;

use App\Models\ResponsabilityCard;
use App\Orchid\Layouts\ResponsabilityCard\ResponsabilityCardEditLayout;
use App\Orchid\Layouts\ResponsabilityCard\AssetSelectionListener;
use Illuminate\Http\Request;
use App\Services\ResponsabilityCardService;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Screen;
use Orchid\Support\Facades\Alert;

class ResponsabilityCardEditScreen extends Screen
{
    /**
     * @var ResponsabilityCard
     */
    public $responsabilityCard;

    /**
     * Fetch data to be displayed on the screen.
     *
     * @return array
     */
    public function query(ResponsabilityCard $responsabilityCard): iterable
    {
        $responsabilityCard->load('assignments.asset');
        
        $assetIds = $responsabilityCard->assignments->pluck('asset_id')->toArray();
        
        return [
            'responsabilityCard' => $responsabilityCard,
            'assets' => $assetIds,
            'observations' => $responsabilityCard->assignments->pluck('observation', 'asset_id')->toArray(),
            'selectedAssets' => \App\Models\Asset::whereIn('id', $assetIds)->get(),
            // Solo se sugiere: el número se escribe a mano para confirmarlo contra la tarjeta física
            'suggestedCode' => $responsabilityCard->exists
                ? null
                : app(ResponsabilityCardService::class)->nextCode('asignacion'),
        ];
    }

    /**
     * The name of the screen displayed in the header.
     *
     * @return string|null
     */
    public function name(): ?string
    {
        return $this->responsabilityCard->exists ? 'Editar Tarjeta de Responsabilidad' : 'Crear Nueva Tarjeta';
    }

    /**
     * The screen's action buttons.
     *
     * @return \Orchid\Screen\Action[]
     */
    public function commandBar(): iterable
    {
        return [
            Button::make('Guardar')
                ->icon('bs.check-circle')
                ->method('save'),

            Button::make('Eliminar')
                ->icon('bs.trash')
                ->method('remove')
                ->confirm('¿Desea eliminar esta tarjeta? Los bienes vinculados volverán a estar disponibles.')
                ->canSee($this->responsabilityCard->exists && (bool) auth()->user()?->hasAccess('sgp.responsability_cards.delete')),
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
            ResponsabilityCardEditLayout::class,
            AssetSelectionListener::class,
        ];
    }

    /**
     * Las tarjetas de asignación las crea y edita solo el encargado; el
     * asistente las consulta y prepara descargos.
     */
    public function permission(): ?iterable
    {
        return ['sgp.responsability_cards.create'];
    }

    public function save(ResponsabilityCard $responsabilityCard, Request $request, ResponsabilityCardService $cards)
    {
        $request->validate([
            'responsabilityCard.civil_servant_id' => 'required|exists:civil_servants,id',
            'responsabilityCard.assignment_code' => 'required|string|max:50',
            'responsabilityCard.assign_date' => 'required|date',
        ]);

        $codes = $cards->save(
            $responsabilityCard,
            $request->input('responsabilityCard'),
            $request->input('assets', []) ?? [],
            $request->input('observations', []) ?? [],
            'asignacion'
        );

        Alert::info('Tarjeta de responsabilidad guardada exitosamente.' . (count($codes) > 1 ? ' Se generaron las tarjetas No. ' . implode(', ', $codes) . '.' : ''));

        return redirect()->route('platform.responsability_card.list');
    }

    public function remove(ResponsabilityCard $responsabilityCard, ResponsabilityCardService $cards)
    {
        abort_unless(auth()->user()?->hasAccess('sgp.responsability_cards.delete'), 403);

        try {
            $cards->delete($responsabilityCard);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Alert::error($e->validator->errors()->first());

            return redirect()->route('platform.responsability_card.edit', $responsabilityCard);
        }

        Alert::info('Tarjeta eliminada. Los bienes que tenía vigentes volvieron a su estado anterior.');

        return redirect()->route('platform.responsability_card.list');
    }
}
