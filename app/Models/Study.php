<?php

namespace App\Models;

use App\Enums\StudyStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Study extends Model
{
    use HasFactory;

    protected $fillable = [
        'patient_id',
        'branch_id',
        'equipment_id',
        'payer_id',
        'doctor_id',
        'technician_id',
        'radiologist_id',
        'study_date',
        'scheduled_end',
        'status',
        'placeholder_reason',
        'notes',
        'delivered_to',
        'delivered_at',
        'cancel_reason',
        'cancelled_at',
        'cancelled_by',
    ];

    protected function casts(): array
    {
        return [
            'study_date' => 'datetime',
            'scheduled_end' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'status' => StudyStatus::class,
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function radiologist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'radiologist_id');
    }

    public function studyTypes(): BelongsToMany
    {
        return $this->belongsToMany(StudyType::class, 'study_study_type');
    }

    public function costs(): HasMany
    {
        return $this->hasMany(StudyCost::class);
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_study');
    }

    /** Facturas (CFDI) que incluyen este estudio (pivot invoice_study). Para el indicador facturado/no. */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_study');
    }

    public function resultTokens(): HasMany
    {
        return $this->hasMany(ResultToken::class);
    }

    public function anesthesiaRecord()
    {
        return $this->hasOne(AnesthesiaRecord::class);
    }

    /** Hoja de Ingreso/Admisión (NOM-004/NOM-026): una por procedimiento. */
    public function admissionRecord()
    {
        return $this->hasOne(AdmissionRecord::class);
    }

    /** Solicitudes de estudios de laboratorio/gabinete (NOM-026: preoperatorios). */
    public function labOrders()
    {
        return $this->hasMany(LabOrder::class);
    }

    /** Documentos adjuntos del procedimiento (PDF de laboratorios externos, valoraciones…). */
    public function clinicalFiles()
    {
        return $this->hasMany(ClinicalFile::class);
    }

    public function surgicalChecklist()
    {
        return $this->hasOne(SurgicalChecklist::class);
    }

    public function consentForms(): HasMany
    {
        return $this->hasMany(ConsentForm::class);
    }

    public function diagnoses(): HasMany
    {
        return $this->hasMany(StudyDiagnosis::class);
    }

    public function bedAssignments(): HasMany
    {
        return $this->hasMany(BedAssignment::class);
    }

    public function currentBedAssignment()
    {
        return $this->hasOne(BedAssignment::class)->whereNull('released_at')->latestOfMany('assigned_at');
    }

    public function surgicalNote()
    {
        return $this->hasOne(SurgicalNote::class);
    }

    public function clinicalNotes(): HasMany
    {
        return $this->hasMany(ClinicalNote::class);
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class);
    }

    /** Cirugía ligada (si el estudio nació de AgendaQX). */
    public function surgery(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Surgery::class);
    }

    /** Kárdex de Enfermería (hoja de administración de medicamentos). */
    public function kardex(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(NursingKardex::class);
    }

    public function materialConsumptions(): HasMany
    {
        return $this->hasMany(StudyMaterialConsumption::class);
    }

    public function nursingRecords(): HasMany
    {
        return $this->hasMany(NursingRecord::class);
    }

    /** Fotografías clínicas (Pre-QX / Post-QX inmediato / Seguimiento). */
    public function photos(): HasMany
    {
        return $this->hasMany(ClinicalPhoto::class)->latest('captured_at');
    }

    /** Implantes/prótesis con trazabilidad (serie/lote/caducidad). */
    public function implants(): HasMany
    {
        return $this->hasMany(Implant::class)->latest('id');
    }

    /** Solicitudes de estudio histopatológico (pieza/muestra) del procedimiento. */
    public function pathologyStudies(): HasMany
    {
        return $this->hasMany(PathologyStudy::class)->latest('id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    // Dynamic Financial Accessors (derived, no cached flags)
    
    public function totalPrice(): float
    {
        return (float) $this->costs->sum('price');
    }

    public function totalPaid(): float
    {
        return (float) $this->payments->sum('total');
    }

    public function isPaid(): bool
    {
        // Source of truth: existence of a completed payment relation
        return $this->payments->isNotEmpty();
    }

    public function scopeStatus(Builder $query, StudyStatus $status): Builder
    {
        return $query->where('status', $status->value);
    }
}
