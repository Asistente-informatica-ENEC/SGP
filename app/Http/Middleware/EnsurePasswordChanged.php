<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Orchid\Access\Impersonation;
use Orchid\Support\Facades\Alert;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quien entra con una contraseña puesta por el administrador (o la inicial)
 * solo puede ir a su perfil a cambiarla, o cerrar sesión.
 */
class EnsurePasswordChanged
{
    /**
     * Routes the user is allowed to visit before changing their password.
     */
    protected array $allowedRoutes = [
        'platform.profile',
        'platform.logout',
        'platform.switch.logout',
        'platform.login.lock',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (
            $user &&
            $user->must_change_password &&
            // El administrador que personifica a un usuario no debe quedar atrapado
            !Impersonation::isSwitch() &&
            !in_array($request->route()?->getName(), $this->allowedRoutes, true) &&
            !$request->is(trim(config('platform.prefix', 'admin'), '/') . '/switch-logout')
        ) {
            Alert::warning('Debe cambiar su contraseña antes de continuar.');

            return redirect()->route('platform.profile');
        }

        return $next($request);
    }
}
