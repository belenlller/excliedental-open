<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Receta médica (Expediente Quirúrgico). Versionada NOM-004: finalizada = inmutable;
 * las correcciones crean una nueva versión en el mismo note_group.
 */
class Prescription extends Model
{
    protected $fillable = [
        'patient_id', 'study_id', 'user_id', 'diagnosis', 'items', 'indications',
        'discharge_instructions', 'note_group', 'is_current', 'version', 'finalized_at', 'approved_by',
    ];

    /** Llaves de la Hoja de Indicaciones al alta (fusionada dentro de la receta). */
    public const DISCHARGE_KEYS = ['diet', 'activity', 'wound_care', 'warning_signs', 'follow_up', 'emergency_contact'];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'discharge_instructions' => 'array',
            'finalized_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function prescriber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
