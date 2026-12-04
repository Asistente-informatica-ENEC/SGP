<?php

namespace App\Models;

use Orchid\Filters\Types\Like;
use Orchid\Filters\Types\Where;
use Orchid\Filters\Types\WhereDateStartEnd;
use Orchid\Platform\Models\User as Authenticatable;

class User extends Authenticatable
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar',
        'must_change_password',
    ];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
        'permissions',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'permissions'          => 'array',
        'email_verified_at'    => 'datetime',
        'must_change_password' => 'boolean',
        'is_asset_manager'     => 'boolean',
    ];

    /**
     * Funcionario al que corresponde esta cuenta (para firmas y tarjetas).
     * civil_servant_id e is_asset_manager no son asignables en masa: solo se
     * cambian desde la edición de usuarios.
     */
    public function civilServant()
    {
        return $this->belongsTo(CivilServant::class);
    }

    /**
     * Al cambiar la contraseña se quita la obligación de cambiarla, salvo que
     * quien la cambie la vuelva a exigir (el administrador al asignar una nueva).
     */
    protected static function boot(): void
    {
        parent::boot();

        static::updating(function (self $user) {
            if ($user->isDirty('password') && !$user->isDirty('must_change_password')) {
                $user->must_change_password = false;
            }
        });
    }

    /**
     * The attributes for which you can use filters in url.
     *
     * @var array
     */
    protected $allowedFilters = [
           'id'         => Where::class,
           'name'       => Like::class,
           'email'      => Like::class,
           'updated_at' => WhereDateStartEnd::class,
           'created_at' => WhereDateStartEnd::class,
    ];

    /**
     * The attributes for which can use sort in url.
     *
     * @var array
     */
    protected $allowedSorts = [
        'id',
        'name',
        'email',
        'updated_at',
        'created_at',
    ];
}
