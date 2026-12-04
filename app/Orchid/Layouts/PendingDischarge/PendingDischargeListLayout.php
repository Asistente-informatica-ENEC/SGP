<?php

namespace App\Orchid\Layouts\PendingDischarge;

use App\Models\PendingDischarge;
use Illuminate\Support\Str;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class PendingDischargeListLayout extends Table
{
    protected $target = 'pending';

    protected function columns(): iterable
    {
        return [
            TD::make('select', '<input type="checkbox" checked onclick="document.querySelectorAll(\'.pending-checkbox\').forEach(c => c.checked = this.checked)" title="Seleccionar todos">')
                ->width('40px')
                ->align(TD::ALIGN_CENTER)
                ->render(fn (PendingDischarge $p) => '<input type="checkbox" class="pending-checkbox" name="pending_ids[]" value="' . $p->id . '" checked>'),

            TD::make('civil_servant', 'Funcionario / a cargo de')
                ->render(fn (PendingDischarge $p) => e($p->civilServant->name)),

            TD::make('sicoin', 'SICOIN')
                ->render(fn (PendingDischarge $p) => e($p->asset->sicoin)),

            TD::make('description', 'Descripción')
                ->style('max-width: 320px; white-space: normal;')
                ->render(fn (PendingDischarge $p) => '<span title="' . e($p->asset->description) . '">' . e(Str::limit($p->asset->description, 60)) . '</span>'),

            TD::make('value', 'Valor')
                ->align(TD::ALIGN_RIGHT)
                ->render(fn (PendingDischarge $p) => 'Q ' . number_format((float) $p->asset->value, 2)),

            TD::make('type', 'Tipo')
                ->render(fn (PendingDischarge $p) => match ($p->type) {
                    'mal_estado' => '<span class="badge bg-warning text-dark">Mal estado</span>',
                    'reparado' => '<span class="badge bg-success">Salida: reparado</span>',
                    'baja' => '<span class="badge bg-dark">Salida: baja</span>',
                    default => '<span class="badge bg-secondary">A disponible</span>',
                }),

            TD::make('observation', 'Observación')
                ->style('max-width: 220px; white-space: normal;')
                ->render(fn (PendingDischarge $p) => e($p->observation)),

            TD::make('requested', 'Preparado por')
                ->render(fn (PendingDischarge $p) => e(optional($p->requester)->name ?? '—')
                    . '<br><small class="text-muted">' . $p->created_at->format('d/m/Y H:i') . '</small>'),
        ];
    }

    protected function textNotFound(): string
    {
        return 'No hay descargos pendientes';
    }

    protected function subNotFound(): string
    {
        return 'Los descargos que se preparen desde Bienes o desde el Kardex aparecerán aquí para generar sus tarjetas.';
    }
}
