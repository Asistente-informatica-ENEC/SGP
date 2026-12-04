<?php

namespace App\Orchid\Layouts\Asset;

use App\Models\Asset;
use App\Services\ResponsabilityCardService;
use Illuminate\Support\Str;
use Orchid\Screen\Actions\DropDown;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Actions\ModalToggle;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

/**
 * Bienes dados de baja o sustraídos: ya no forman parte del inventario, pero se
 * conservan con su historial para consulta.
 */
class AssetOutOfInventoryLayout extends Table
{
    protected $target = 'outAssets';

    protected function columns(): iterable
    {
        return [
            TD::make('sicoin', 'SICOIN')
                ->render(fn (Asset $asset) => ModalToggle::make($asset->sicoin)
                    ->modal('viewAssetModal')
                    ->modalTitle('Detalles del Bien - ' . $asset->sicoin)
                    ->method('redirectToEdit')
                    ->asyncParameters(['asset' => $asset->id])),

            TD::make('description', 'Descripción')
                ->style('max-width: 380px; white-space: normal;')
                ->render(fn (Asset $asset) => '<span title="' . e($asset->description) . '">' . e(Str::limit($asset->description, 60)) . '</span>'),

            TD::make('value', 'Valor')
                ->align(TD::ALIGN_RIGHT)
                ->render(fn (Asset $asset) => 'Q ' . number_format((float) $asset->value, 2)),

            TD::make('category', 'Categoría'),

            TD::make('state', 'Estado')
                ->render(fn (Asset $asset) => $asset->state === 'DE BAJA'
                    ? '<span class="badge bg-dark">DE BAJA</span>'
                    : '<span class="badge bg-danger">SUSTRAÍDO</span>'),

            TD::make('record', 'Registro')
                ->render(function (Asset $asset) {
                    $exit = $this->exitMovement($asset);

                    if (!$exit) {
                        return '<span class="text-muted">Registro manual</span>';
                    }

                    return 'Tarjeta de salida No. ' . e($exit->responsabilityCard->formatted_code)
                        . '<br><small class="text-muted">' . optional($exit->date)->format('d/m/Y') . '</small>';
                }),

            TD::make('observation', 'Observación')
                ->style('max-width: 260px; white-space: normal;')
                ->render(fn (Asset $asset) => e($this->exitMovement($asset)?->observation ?? '—')),

            TD::make('Acciones')
                ->align(TD::ALIGN_CENTER)
                ->render(fn (Asset $asset) => DropDown::make()
                    ->icon('bs.three-dots-vertical')
                    ->list([
                        ModalToggle::make('Ver Historial')
                            ->icon('bs.clock-history')
                            ->modal('assetHistoryModal')
                            ->method('asyncGetAssetHistory')
                            ->modalTitle('Historial del Bien - ' . $asset->sicoin)
                            ->asyncParameters(['asset' => $asset->id]),

                        // Revertir una baja o un sustraído es del encargado
                        Link::make('Editar')
                            ->icon('bs.pencil')
                            ->route('platform.asset.edit', $asset)
                            ->canSee((bool) auth()->user()?->hasAccess('sgp.assets.write_off')),
                    ])),
        ];
    }

    /**
     * Movimiento de la tarjeta de salida que dio de baja el bien, si lo hubo.
     */
    private function exitMovement(Asset $asset)
    {
        $latest = $asset->latestAssignment;

        return $latest?->responsabilityCard?->type === ResponsabilityCardService::TYPE_EXIT
            && $latest->exit_reason === 'baja'
            && $asset->state === 'DE BAJA'
            ? $latest
            : null;
    }

    protected function textNotFound(): string
    {
        return 'No hay bienes dados de baja ni sustraídos';
    }

    protected function subNotFound(): string
    {
        return 'Los bienes que salgan del inventario por baja o sustracción aparecerán aquí con su historial.';
    }
}
