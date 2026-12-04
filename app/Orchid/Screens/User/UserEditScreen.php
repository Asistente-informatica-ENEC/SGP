<?php

declare(strict_types=1);

namespace App\Orchid\Screens\User;

use App\Orchid\Layouts\Role\RolePermissionLayout;
use App\Orchid\Layouts\User\UserAssetsLayout;
use App\Orchid\Layouts\User\UserEditLayout;
use App\Orchid\Layouts\User\UserPasswordLayout;
use App\Orchid\Layouts\User\UserRoleLayout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Orchid\Access\Impersonation;
use App\Models\CivilServant;
use App\Models\User;
use App\Services\FixedAssetsManager;
use Orchid\Screen\Action;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Screen;
use Orchid\Support\Color;
use Orchid\Support\Facades\Alert;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class UserEditScreen extends Screen
{
    /**
     * @var User
     */
    public $user;

    /**
     * Fetch data to be displayed on the screen.
     *
     * @return array
     */
    public function query(User $user): iterable
    {
        $user->load(['roles']);

        return [
            'user'       => $user,
            'permission' => $user->statusOfPermissions(),
        ];
    }

    /**
     * The name of the screen displayed in the header.
     */
    public function name(): ?string
    {
        return $this->user->exists ? 'Editar Usuario' : 'Crear Usuario';
    }

    /**
     * Display header description.
     */
    public function description(): ?string
    {
        return 'Perfil del usuario y privilegios, incluyendo su rol asociado.';
    }

    public function permission(): ?iterable
    {
        return [
            'platform.systems.users',
        ];
    }

    /**
     * The screen's action buttons.
     *
     * @return Action[]
     */
    public function commandBar(): iterable
    {
        return [
            Button::make('Marcar como encargado vigente')
                ->icon('bs.award')
                ->confirm('Este usuario pasará a firmar todas las tarjetas y a tener a su cargo los bienes en mal estado. El encargado anterior dejará de serlo.')
                ->method('markAsManager')
                ->canSee($this->user->exists && !$this->user->is_asset_manager),

            Button::make(__('Impersonate user'))
                ->icon('bg.box-arrow-in-right')
                ->confirm(__('You can revert to your original state by logging out.'))
                ->method('loginAs')
                ->canSee($this->user->exists && $this->user->id !== \request()->user()->id),

            Button::make(__('Remove'))
                ->icon('bs.trash3')
                ->confirm(__('Once the account is deleted, all of its resources and data will be permanently deleted. Before deleting your account, please download any data or information that you wish to retain.'))
                ->method('remove')
                ->canSee($this->user->exists),

            Button::make(__('Save'))
                ->icon('bs.check-circle')
                ->method('save'),
        ];
    }

    /**
     * @return \Orchid\Screen\Layout[]
     */
    public function layout(): iterable
    {
        return [

            Layout::block(UserEditLayout::class)
                ->title(__('Profile Information'))
                ->description(__('Update your account\'s profile information and email address.'))
                ->commands(
                    Button::make(__('Save'))
                        ->type(Color::BASIC)
                        ->icon('bs.check-circle')
                        ->canSee($this->user->exists)
                        ->method('save')
                ),

            Layout::block(UserPasswordLayout::class)
                ->title(__('Password'))
                ->description(__('Ensure your account is using a long, random password to stay secure.'))
                ->commands(
                    Button::make(__('Save'))
                        ->type(Color::BASIC)
                        ->icon('bs.check-circle')
                        ->canSee($this->user->exists)
                        ->method('save')
                ),

            Layout::block(UserAssetsLayout::class)
                ->title('Activos fijos')
                ->description('Funcionario que corresponde a esta cuenta y si es el encargado de activos fijos vigente.')
                ->commands(
                    Button::make(__('Save'))
                        ->type(Color::BASIC)
                        ->icon('bs.check-circle')
                        ->canSee($this->user->exists)
                        ->method('save')
                ),

            Layout::block(UserRoleLayout::class)
                ->title(__('Roles'))
                ->description(__('A Role defines a set of tasks a user assigned the role is allowed to perform.'))
                ->commands(
                    Button::make(__('Save'))
                        ->type(Color::BASIC)
                        ->icon('bs.check-circle')
                        ->canSee($this->user->exists)
                        ->method('save')
                ),

            Layout::block(RolePermissionLayout::class)
                ->title(__('Permissions'))
                ->description(__('Allow the user to perform some actions that are not provided for by his roles'))
                ->commands(
                    Button::make(__('Save'))
                        ->type(Color::BASIC)
                        ->icon('bs.check-circle')
                        ->canSee($this->user->exists)
                        ->method('save')
                ),

        ];
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function save(User $user, Request $request)
    {
        $request->validate([
            'user.email' => [
                'required',
                Rule::unique(User::class, 'email')->ignore($user),
            ],
            'user.civil_servant_id' => [
                'nullable',
                Rule::exists(CivilServant::class, 'id'),
                Rule::unique(User::class, 'civil_servant_id')->ignore($user),
            ],
        ], [
            'user.civil_servant_id.unique' => 'Ese funcionario ya está vinculado a otro usuario.',
        ]);

        $permissions = collect($request->get('permissions'))
            ->map(fn ($value, $key) => [base64_decode($key) => $value])
            ->collapse()
            ->toArray();

        // Si cambia el funcionario del encargado vigente, lo ya emitido conserva su firma
        if ($user->is_asset_manager && (int) $user->civil_servant_id !== (int) $request->input('user.civil_servant_id')) {
            app(FixedAssetsManager::class)->freezeUnsignedCards();
        }

        // La contraseña que pone el administrador es temporal: el usuario debe
        // cambiarla al entrar. Si el administrador cambia la suya, no.
        $user->when($request->filled('user.password'), function (Builder $builder) use ($request) {
            $model = $builder->getModel();
            $model->password = Hash::make($request->input('user.password'));
            $model->must_change_password = !$model->exists || $model->id !== $request->user()?->id;
        });

        $user
            ->fill($request->collect('user')->except(['password', 'permissions', 'roles'])->toArray())
            ->forceFill([
                'permissions'      => $permissions,
                'civil_servant_id' => $request->input('user.civil_servant_id') ?: null,
            ])
            ->save();

        $user->replaceRoles($request->input('user.roles'));

        $this->dropManagerIfNoLongerValid($user->refresh()->load('roles'));

        Toast::info('Usuario guardado correctamente.');

        return redirect()->route('platform.systems.users');
    }

    public function markAsManager(User $user, FixedAssetsManager $manager)
    {
        $manager->designate($user);

        Toast::info("{$user->name} es ahora el encargado de activos fijos vigente.");

        return redirect()->route('platform.systems.users.edit', $user);
    }

    /**
     * Si el encargado vigente pierde el rol o su funcionario, deja de serlo.
     */
    private function dropManagerIfNoLongerValid(User $user): void
    {
        if (!$user->is_asset_manager) {
            return;
        }

        if ($user->inRole(FixedAssetsManager::ROLE_MANAGER) && $user->civil_servant_id) {
            return;
        }

        app(FixedAssetsManager::class)->freezeUnsignedCards();
        $user->forceFill(['is_asset_manager' => false])->save();

        Alert::warning("{$user->name} dejó de ser el encargado de activos fijos vigente porque ya no tiene el rol de encargado o un funcionario vinculado. Marque al nuevo encargado; mientras tanto no se podrán registrar bienes en mal estado y las tarjetas saldrán sin nombre en la firma del encargado.");
    }

    /**
     * @throws \Exception
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function remove(User $user)
    {
        $user->delete();

        Toast::info('Usuario eliminado correctamente.');

        return redirect()->route('platform.systems.users');
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function loginAs(User $user)
    {
        Impersonation::loginAs($user);

        Toast::info('Ahora estás personificando a este usuario.');

        return redirect()->route(config('platform.index'));
    }
}
