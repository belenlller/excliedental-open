<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicalPhoto extends Model
{
    protected $fillable = [
        'study_id', 'patient_id', 'category', 'path', 'original_name',
        'mime', 'size', 'captured_at', 'notes', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['captured_at' => 'datetime'];
    }

    /** Categorías válidas (módulo de cirugía plástica). */
    public const CATEGORIES = [
        'pre_qx' => 'Pre-QX',
        'post_qx_inmediato' => 'Post-QX inmediato',
        'seguimiento' => 'Seguimiento',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
