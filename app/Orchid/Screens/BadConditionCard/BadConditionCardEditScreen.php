<?php

namespace App\Orchid\Screens\BadConditionCard;

use App\Models\ResponsabilityCard;
use App\Orchid\Layouts\BadConditionCard\BadConditionCardEditLayout;
use App\Orchid\Layouts\ResponsabilityCard\AssetSelectionListener;
use Illuminate\Http\Request;
use App\Services\FixedAssetsManager;
use App\Services\ResponsabilityCardService;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Screen;
use Orchid\Support\Facades\Alert;

class BadConditionCardEditScreen extends Screen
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

        // Las tarjetas nuevas de mal estado van, por defecto, a nombre del encargado vigente
        if (!$responsabilityCard->exists && !$responsabilityCard->civil_servant_id) {
            $responsabilityCard->civil_servant_id = app(FixedAssetsManager::class)->currentServant()?->id;
        }
        
        $assetIds = $responsabilityCard->assignments->pluck('asset_id')->toArray();
        
        return [
            'responsabilityCard' => $responsabilityCard,
            'assets' => $assetIds,
            'observations' => $responsabilityCard->assignments->pluck('observation', 'asset_id')->toArray(),
            'selectedAssets' => \App\Models\Asset::whereIn('id', $assetIds)->get(),
            // Solo se sugiere: el número se escribe a mano para confirmarlo contra la tarjeta física
            'suggestedCode' => $responsabilityCard->exists
                ? null
                : app(ResponsabilityCardService::class)->nextCode('mal_estado'),
        ];
    }

    /**
     * The name of the screen displayed in the header.
     *
     * @return string|null
     */
    public function name(): ?string
    {
        return $this->responsabilityCard->exists ? 'Editar Tarjeta de Mal Estado' : 'Crear Nueva Tarjeta de Mal Estado';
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
                ->canSee($this->responsabilityCard->exists),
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
            BadConditionCardEditLayout::class,
            AssetSelectionListener::class,
        ];
    }

    public function permission(): ?iterable
    {
        return ['sgp.bad_condition.view'];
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
            'mal_estado'
        );

        Alert::info('Tarjeta de mal estado guardada exitosamente.' . (count($codes) > 1 ? ' Se generaron las tarjetas No. ' . implode(', ', $codes) . '.' : ''));

        return redirect()->route('platform.bad_condition_card.list');
    }

    public function remove(ResponsabilityCard $responsabilityCard, ResponsabilityCardService $cards)
    {
        $cards->delete($responsabilityCard);

        Alert::info('Tarjeta de mal estado eliminada. Los bienes que tenía vigentes volvieron a su estado anterior.');

        return redirect()->route('platform.bad_condition_card.list');
    }
}
