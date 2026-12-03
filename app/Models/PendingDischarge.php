<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Orchid\Screen\AsSource;

/**
 * Descargo preparado que espera a que el encargado genere su tarjeta.
 * Mientras exista, el bien sigue ASIGNADO y no se puede mover.
 */
class PendingDischarge extends Model
{
    use AsSource;

    public const TYPES = [
        'descargo' => 'Devolver a disponible',
        'mal_estado' => 'Mal estado',
    ];

    protected $fillable = [
        'asset_id',
        'civil_servant_id',
        'type',
        'observation',
        'requested_by',
    ];

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function civilServant()
    {
        return $this->belongsTo(CivilServant::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
