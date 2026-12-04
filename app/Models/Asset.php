<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Orchid\Screen\AsSource;
use Orchid\Filters\Filterable;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Asset extends Model
{
    use AsSource, Filterable, HasFactory;
    protected $casts = [
        'date' => 'date',
    ];

    /** Estados de los bienes que forman parte del inventario vigente. */
    public const ACTIVE_STATES = ['DISPONIBLE', 'ASIGNADO', 'EN MAL ESTADO'];

    /** Bienes que salieron del inventario; se conservan para consulta e historial. */
    public const OUT_OF_INVENTORY_STATES = ['DE BAJA', 'SUSTRAÍDO'];

    /**
     * Filtra por un grupo de estados y, si se indica, por uno de ellos.
     * Un estado de otro grupo no devuelve nada.
     */
    public function scopeInStates($query, array $states, ?string $state = null)
    {
        if ($state) {
            return in_array($state, $states, true)
                ? $query->where('state', $state)
                : $query->whereRaw('1 = 0');
        }

        return $query->whereIn('state', $states);
    }

    /**
     * Búsqueda por SICOIN o descripción, categoría y fecha de alta.
     */
    public function scopeSearch($query, array $filters)
    {
        return $query
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q
                ->where('sicoin', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")))
            ->when($filters['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
            ->when($filters['date'] ?? null, fn ($q, $date) => $q->whereDate('date', $date));
    }

    protected $fillable = [
        'sicoin',
        'description',
        'inventory_book',
        'folio_number',
        'value',
        'state',
        'category',
        'date',
    ];

    public function assignments()
    {
        return $this->hasMany(Assignment::class);
    }

    public function latestAssignment()
    {
        return $this->hasOne(Assignment::class)->latestOfMany();
    }

    /** Descargo preparado que espera su tarjeta (el bien queda bloqueado mientras tanto). */
    public function pendingDischarge()
    {
        return $this->hasOne(PendingDischarge::class);
    }

    public function removal()
    {
        return $this->hasOne(AssetRemoval::class);
    }

    public function scopeDisponible($query)
    {
        return $query->where('state', 'DISPONIBLE');
    }

    /**
     * @param string $value
     */
    public function setStateAttribute($value)
    {
        $this->attributes['state'] = strtoupper($value);
    }
}
