<?php

namespace App\Orchid\Layouts\BadConditionCard;

use App\Models\CivilServant;
use App\Models\Asset;
use Orchid\Screen\Field;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\Relation;
use Orchid\Screen\Fields\DateTimer;
use Orchid\Screen\Layouts\Rows;

class BadConditionCardEditLayout extends Rows
{
    /**
     * Views.
     *
     * @return Field[]
     */
    protected function fields(): iterable
    {
        return [
            Relation::make('responsabilityCard.civil_servant_id')
                ->fromModel(CivilServant::class, 'name')
                ->title('Encargado Responsable')
                ->required()
                ->help('Por defecto, el encargado de activos fijos vigente.'),

            $this->assignmentCodeField(),

            DateTimer::make('responsabilityCard.assign_date')
                ->title('Fecha de Emisión')
                ->placeholder('Seleccionar fecha')
                ->format('Y-m-d')
                ->required(),
        ];
    }

    /**
     * El número se ingresa a mano; en tarjetas nuevas se muestra el siguiente
     * número libre como sugerencia, sin rellenar el campo.
     */
    private function assignmentCodeField(): Input
    {
        $field = Input::make('responsabilityCard.assignment_code')
            ->title('Tarjeta')
            ->required();

        $suggested = $this->query->get('suggestedCode');

        if (!$suggested) {
            return $field->placeholder('Ej: No. 100');
        }

        return $field
            ->placeholder('Sugerido: ' . $suggested)
            ->help("Siguiente número disponible para bienes en mal estado: <strong>{$suggested}</strong>. Escríbalo para confirmarlo; si los bienes no caben en una hoja, las siguientes tarjetas tomarán los números consecutivos.");
    }
}
