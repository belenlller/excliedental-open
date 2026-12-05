<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Patient extends Model
{
    use HasFactory;
    use Searchable; // Búsqueda vía Scout (Meilisearch en prod, database como fallback)

    // Exponer accesores derivados en la serialización a Inertia/JSON.
    protected $appends = ['full_name', 'age'];

    protected $fillable = [
        'first_name',
        'paternal_last_name',
        'maternal_last_name',
        'gender',
        'curp',
        'birth_date',
        'state',
        'municipality',
        'address',
        'phone_primary',
        'phone_secondary',
        'occupation',
        'civil_status',
        'email',
        'referred_by',
        'medical_history',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'medical_history' => 'array', // Auto JSON cast
    ];

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function allergies(): HasMany
    {
        return $this->hasMany(PatientAllergy::class);
    }

    public function antecedents(): HasMany
    {
        return $this->hasMany(PatientAntecedent::class);
    }

    public function clinicalNotes(): HasMany
    {
        return $this->hasMany(ClinicalNote::class);
    }

    public function clinicalFiles(): HasMany
    {
        return $this->hasMany(ClinicalFile::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->first_name} {$this->paternal_last_name} {$this->maternal_last_name}")
        );
    }

    /** Edad en años cumplidos, derivada de birth_date (null si no hay fecha). */
    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->birth_date ? $this->birth_date->age : null
        );
    }

    /**
     * Documento que se indexa en el motor de búsqueda. Sólo campos buscables
     * (texto): el resto (edad, conteo de estudios) se calcula al hidratar el modelo.
     */
    public function toSearchableArray(): array
    {
        // Sólo columnas REALES y de texto: el engine `database` (fallback de prod)
        // hace LIKE sobre cada clave, así que no puede incluir accesores como
        // full_name. Meilisearch matchea igual a través de los campos de nombre.
        return [
            'first_name' => $this->first_name,
            'paternal_last_name' => $this->paternal_last_name,
            'maternal_last_name' => $this->maternal_last_name,
            'email' => $this->email,
            'phone_primary' => $this->phone_primary,
            'phone_secondary' => $this->phone_secondary,
        ];
    }
}
