<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consentimiento informado (NOM-004 §10). signed_at null = pendiente de firma.
 *
 * 'conformidad_cita_dental' = firma del paciente (o responsable) en cada cita, que la
 * NOM-013-SSA2-2015 (9.2.2.9) pide en la historia clínica bucal. Reutiliza el flujo de
 * consentimiento ligado al estudio/cita: alta pendiente → firma con testigos → impreso.
 */
class ConsentForm extends Model
{
    public const TYPES = [
        'procedimiento' => 'Procedimiento quirúrgico',
        'anestesia' => 'Anestesia',
        'fotografia_clinica' => 'Fotografía clínica',
        'transfusion' => 'Transfusión',
        'datos_personales' => 'Datos personales (LFPDPPP)',
        'ingreso_hospitalario' => 'Ingreso hospitalario',
        'egreso_voluntario' => 'Egreso voluntario (NOM-004 §10.2)',
        'conformidad_cita_dental' => 'Firma del paciente en la cita dental (NOM-013 9.2.2.9)',
    ];

    protected $fillable = [
        'patient_id', 'study_id', 'created_by', 'type', 'content',
        'signature_path', 'witness', 'witness2', 'signed_at',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
