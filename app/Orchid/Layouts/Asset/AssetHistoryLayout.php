<?php

namespace App\Orchid\Layouts\Asset;

use App\Models\Assignment;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class AssetHistoryLayout extends Table
{
    /**
     * Data source.
     *
     * @var string
     */
    protected $target = 'assetHistory';

    /**
     * @return TD[]
     */
    protected function columns(): iterable
    {
        return [
            TD::make('date', 'Fecha')
                ->render(fn (Assignment $assignment) => \Carbon\Carbon::parse($assignment->date)->format('d/m/Y g:i A')),

            TD::make('responsabilityCard.type', 'Movimiento')
                ->render(function (Assignment $assignment) {
                    return \App\Services\ResponsabilityCardService::typeBadge(
                        $assignment->responsabilityCard->type ?? 'asignacion',
                        $assignment->exit_reason,
                    );
                }),

            TD::make('responsabilityCard.civilServant.name', 'Funcionario Responsable')
                ->render(function (Assignment $assignment) {
                    return $assignment->responsabilityCard->civilServant->name ?? 'Desconocido';
                }),

            TD::make('responsabilityCard.assignment_code', 'Comprobante')
                ->render(function (Assignment $assignment) {
                    return 'No. ' . ($assignment->responsabilityCard->formatted_code ?? 'N/A');
                }),

            TD::make('observation', 'Observaciones')
                ->style('max-width: 250px; white-space: normal;')
                ->render(fn (Assignment $assignment) => $assignment->observation ?? '-'),
        ];
    }

    protected function textNotFound(): string
    {
        return 'No hay historial de movimientos para este bien.';
    }
}
