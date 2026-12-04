<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Orchid\Screen\AsSource;
use Orchid\Filters\Filterable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Services\FixedAssetsManager;

class ResponsabilityCard extends Model
{
    use AsSource, Filterable, HasFactory;

    protected $casts = [
        'assign_date' => 'datetime',
        'update_date' => 'datetime',
    ];

    protected $fillable = [
        'civil_servant_id',
        'assign_name',
        'role',
        'assignment_code',
        'type',
        'assign_date',
        'update_date',
    ];

    /**
     * Cada tarjeta queda firmada por el encargado vigente al emitirla; si
     * después cambia el encargado, la tarjeta conserva el nombre original.
     */
    protected static function booted(): void
    {
        static::creating(function (self $card) {
            $card->manager_name ??= app(FixedAssetsManager::class)->currentServant()?->name;
        });
    }

    /**
     * Nombre del encargado que firma la tarjeta. Las que se emitieron sin
     * encargado vigente toman el actual hasta que este cambie.
     */
    public function signingManagerName(): ?string
    {
        return $this->manager_name ?? app(FixedAssetsManager::class)->currentServant()?->name;
    }

    public function civilServant()
    {
        return $this->belongsTo(CivilServant::class);
    }

    public function assignments()
    {
        return $this->hasMany(Assignment::class);
    }

    public function getFormattedCodeAttribute(): string
    {
        return str_pad($this->assignment_code, 3, '0', STR_PAD_LEFT);
    }
}
