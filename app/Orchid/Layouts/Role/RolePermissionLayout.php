<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\Role;

use Illuminate\Support\Collection;
use App\Models\User;
use Orchid\Screen\Field;
use Orchid\Screen\Fields\CheckBox;
use Orchid\Screen\Fields\Group;
use Orchid\Screen\Fields\Label;
use Orchid\Screen\Layouts\Rows;
use Throwable;

class RolePermissionLayout extends Rows
{
    private const COLUMNS = 3;

    /**
     * @var User|null
     */
    private $user;

    /**
     * The screen's layout elements.
     *
     * @throws Throwable
     *
     * @return Field[]
     */
    public function fields(): array
    {
        $this->user = $this->query->get('user');

        return $this->generatedPermissionFields(
            $this->query->getContent('permission')
        );
    }

    private function generatedPermissionFields(Collection $permissionsRaw): array
    {
        return $permissionsRaw
            ->map(fn (Collection $permissions, $title) => $this->makeCheckBoxGroup($permissions, $title))
            ->flatten()
            ->toArray();
    }

    private function makeCheckBoxGroup(Collection $permissions, string $title): Collection
    {
        // El título va en su propia línea para que todas las casillas de una
        // fila arranquen a la misma altura aunque alguna descripción ocupe dos
        // líneas; las columnas son de igual ancho en todas las filas.
        return collect([Label::make('permission_group_'.md5($title))->title($title)])
            ->merge($permissions
                ->map(fn (array $chunks) => $this->makeCheckBox(collect($chunks)))
                ->flatten()
                ->chunk(self::COLUMNS)
                ->map(fn (Collection $checkboxes) => Group::make($checkboxes->values()->toArray())
                    ->alignStart()
                    ->widthColumns(sprintf('repeat(%d, minmax(0, 1fr))', self::COLUMNS))));
    }

    private function makeCheckBox(Collection $chunks): CheckBox
    {
        return CheckBox::make('permissions.'.base64_encode($chunks->get('slug')))
            ->placeholder($chunks->get('description'))
            ->value($chunks->get('active'))
            ->sendTrueOrFalse()
            ->indeterminate($this->getIndeterminateStatus(
                $chunks->get('slug'),
                $chunks->get('active')
            ));
    }

    private function getIndeterminateStatus($slug, $value): bool
    {
        return optional($this->user)->hasAccess($slug) === true && $value === false;
    }
}
