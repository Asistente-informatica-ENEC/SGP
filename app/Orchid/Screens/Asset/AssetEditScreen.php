<?php

namespace App\Orchid\Screens\Asset;

use App\Services\FixedAssetsManager;
use App\Services\ResponsabilityCardService;
use App\Models\Asset;
use Illuminate\Http\Request;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Screen;
use Orchid\Support\Facades\Alert;

class AssetEditScreen extends Screen
{
    public function permission(): ?iterable
    {
        return ['sgp.assets.view'];
    }

    /**
     * @var Asset
     */
    public $asset;

    /**
     * Fetch data to be displayed on the screen.
     *
     * @return array
     */
    public function query(Asset $asset): iterable
    {
        return [
            'asset' => $asset
        ];
    }

    /**
     * The name of the screen displayed in the header.
     *
     * @return string|null
     */
    public function name(): ?string
    {
        return $this->asset->exists ? 'Editar Bien' : 'Registrar Nuevo Bien';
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
                ->confirm('¿Está seguro de que desea eliminar este bien del sistema? Esta acción no se puede deshacer.')
                ->canSee($this->asset->exists && (bool) auth()->user()?->hasAccess('sgp.assets.delete')),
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
            \App\Orchid\Layouts\Asset\AssetEditLayout::class
        ];
    }

    public function save(Asset $asset, Request $request)
    {
        $request->validate([
            'asset.sicoin' => [
                'required',
                \Illuminate\Validation\Rule::unique('assets', 'sicoin')->ignore($asset->id),
            ],
        ], [
            'asset.sicoin.unique' => 'Ya existe un bien registrado con este número SICOIN. Por favor, verifique e intente nuevamente.'
        ]);

        $data = $request->get('asset');

        if (!$asset->exists) {
            $data['state'] = 'DISPONIBLE';
        } else {
            $this->ensureManualStateChangeAllowed($asset, mb_strtoupper((string) ($data['state'] ?? $asset->state)));
        }

        $asset->fill($data)->save();

        Alert::info('Bien guardado correctamente.');

        return redirect()->route('platform.asset.list');
    }

    /**
     * ASIGNADO y EN MAL ESTADO solo se obtienen con tarjetas, y un bien asignado
     * o en mal estado solo vuelve a DISPONIBLE mediante un descargo. A mano solo
     * se permite marcar DE BAJA o SUSTRAÍDO (o revertir esos estados).
     */
    private function ensureManualStateChangeAllowed(Asset $asset, string $newState): void
    {
        if ($newState === $asset->state) {
            return;
        }

        if ($asset->pendingDischarge()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => 'El bien tiene un descargo pendiente. Genere su tarjeta o cancele el pendiente en "Descargos pendientes" antes de cambiar su estado.',
            ]);
        }

        if (in_array($newState, ['ASIGNADO', 'EN MAL ESTADO'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => "El estado {$newState} solo se asigna mediante una tarjeta de responsabilidad o de mal estado.",
            ]);
        }

        $touchesWriteOff = in_array($newState, FixedAssetsManager::WRITE_OFF_STATES, true)
            || in_array($asset->state, FixedAssetsManager::WRITE_OFF_STATES, true);

        if ($touchesWriteOff && !auth()->user()?->hasAccess('sgp.assets.write_off')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => 'Solo el encargado de activos fijos puede marcar un bien DE BAJA o SUSTRAÍDO, o revertir esos estados.',
            ]);
        }

        if ($asset->state === 'EN MAL ESTADO' && !auth()->user()?->hasAccess('sgp.bad_condition.view')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => 'Solo el encargado de activos fijos maneja los bienes en mal estado.',
            ]);
        }

        // Si el estado actual lo dio una tarjeta, solo otra tarjeta lo cambia. Los bienes
        // sin tarjeta que lo respalde (datos anteriores al sistema) se corrigen a mano.
        $latest = $asset->assignments()->with('responsabilityCard')->latest('id')->first();
        if (!$latest || ResponsabilityCardService::stateFor($latest) !== $asset->state) {
            return;
        }

        if ($asset->state === 'EN MAL ESTADO' && $newState === 'DE BAJA') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => 'Un bien en mal estado se da de baja con una salida del inventario de mal estado ("Bienes en Mal Estado" › Preparar salida: baja), para que quede registrada en su tarjeta.',
            ]);
        }

        if ($newState === 'DISPONIBLE' && $asset->state === 'EN MAL ESTADO') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => 'El bien está EN MAL ESTADO. Si se reparó, prepare su salida en "Bienes en Mal Estado" › Preparar salida: reparado.',
            ]);
        }

        if ($newState === 'DISPONIBLE' && $asset->state === 'ASIGNADO') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'asset.state' => 'El bien está ASIGNADO. Para dejarlo DISPONIBLE registre un descargo desde Bienes o desde el Kardex del funcionario.',
            ]);
        }
    }

    public function remove(Asset $asset)
    {
        abort_unless(auth()->user()?->hasAccess('sgp.assets.delete'), 403);

        // Un bien que ya aparece en tarjetas conserva su historial; no se elimina
        if ($asset->assignments()->exists()) {
            Alert::warning("No se puede eliminar el bien {$asset->sicoin}: ya aparece en tarjetas de responsabilidad. Si salió del inventario, cambie su estado a DE BAJA o SUSTRAÍDO.");

            return redirect()->route('platform.asset.edit', $asset);
        }

        $asset->delete();

        Alert::info('Bien eliminado del sistema.');

        return redirect()->route('platform.asset.list');
    }
}
