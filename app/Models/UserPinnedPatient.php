<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fijado por-usuario de un paciente en "Seguimientos Activos".
 * Ownership por `user_id`: cada profesional gestiona solo sus propios pines.
 */
class UserPinnedPatient extends Model
{
    protected $fillable = [
        'user_id',
        'patient_id',
        'status',
        'reason',
        'sort_order',
    ];

    /** Niveles de seguimiento válidos (lista cerrada, validada server-side). */
    public const STATUSES = ['Critico', 'Estable', 'Observacion', 'Nuevo'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
