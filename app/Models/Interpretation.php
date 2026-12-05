<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Interpretation extends Model
{
    use HasFactory;

    protected $fillable = [
        'study_id',
        'study_type_id',
        'user_id',
        'text',
        'tecnica',
        'impresion',
        'diagnoses',
        'is_current',
        'version',
        'status',
        'approved_at',
        'approved_by',
        // Hospital Escuela (docencia)
        'kind',
        'grade',
        'corrective_note',
        'reviewed_by',
        'reviewed_at',
        'draft_seconds',
        'used_template',
        'practice_source_id',
    ];

    protected $casts = [
        'is_current' => 'boolean',
        'approved_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'diagnoses' => 'array',
        'grade' => 'integer',
        'draft_seconds' => 'integer',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_current', true);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 11);
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Maestro que revisó/calificó la práctica del residente. */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Práctica del residente que originó esta interpretación oficial corregida (doble interpretación). */
    public function practiceSource(): BelongsTo
    {
        return $this->belongsTo(Interpretation::class, 'practice_source_id');
    }

    public function scopeOficial(Builder $query): Builder
    {
        return $query->where('kind', 'oficial');
    }

    public function scopePractica(Builder $query): Builder
    {
        return $query->where('kind', 'practica');
    }
}
