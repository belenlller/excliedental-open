<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hoja de Ingreso/Admisión del procedimiento (NOM-004 + NOM-026).
 * Una por estudio; finalizada = inmutable (NOM-004 §5.11).
 */
class AdmissionRecord extends Model
{
    public const ADMISSION_TYPES = [
        'programada' => 'Programada',
        'urgencia' => 'Urgencia',
    ];

    protected $fillable = [
        'study_id', 'patient_id', 'admitted_at', 'admission_type', 'service',
        'referring_doctor', 'responsible_name', 'responsible_relationship', 'responsible_phone',
        'companion_name', 'companion_phone', 'emergency_contact_name', 'emergency_contact_phone',
        'belongings', 'observations', 'rights_card_given', 'privacy_notice_given',
        'admitted_by', 'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'admitted_at' => 'datetime',
            'finalized_at' => 'datetime',
            'rights_card_given' => 'boolean',
            'privacy_notice_given' => 'boolean',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function admitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admitted_by');
    }
}
