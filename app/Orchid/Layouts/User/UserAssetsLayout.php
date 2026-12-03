<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\User;

use App\Models\CivilServant;
use Orchid\Screen\Field;
use Orchid\Screen\Fields\Label;
use Orchid\Screen\Fields\Relation;
use Orchid\Screen\Layouts\Rows;

class UserAssetsLayout extends Rows
{
    /**
     * @return Field[]
     */
    public function fields(): array
    {
        $user = $this->query->get('user');

        return [
            Relation::make('user.civil_servant_id')
                ->fromModel(CivilServant::class, 'name')
                ->allowEmpty()
                ->title('Funcionario vinculado')
                ->help('Registro de funcionario de esta persona. Del encargado vigente se toman el nombre y cargo para la firma de las tarjetas, y a su nombre quedan los bienes en mal estado.'),

            Label::make('assetManagerStatus')
                ->title('Encargado de activos fijos vigente')
                ->value($user?->is_asset_manager
                    ? 'Sí. Este usuario firma las tarjetas y tiene a su cargo los bienes en mal estado.'
                    : 'No. Use "Marcar como encargado vigente" (requiere el rol Encargado de Activos Fijos y un funcionario vinculado).'),
        ];
    }
}
