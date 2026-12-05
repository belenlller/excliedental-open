<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payer extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'active',
        'category',
    ];

    /** Particular / convenio / aseguradora (tipo de paciente de la hoja médica quirúrgica). */
    public const CATEGORIES = [
        'particular' => 'Particular',
        'convenio' => 'Convenio',
        'aseguradora' => 'Aseguradora',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function prices(): HasMany
    {
        return $this->hasMany(PriceList::class);
    }

    public function feeRules(): HasMany
    {
        return $this->hasMany(FeeRule::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
