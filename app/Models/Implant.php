<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Implant extends Model
{
    protected $fillable = [
        'study_id', 'patient_id', 'description', 'brand', 'model',
        'serial_number', 'lot_number', 'expiry_date', 'laterality',
        'quantity', 'notes', 'registered_by',
    ];

    protected function casts(): array
    {
        return ['expiry_date' => 'date', 'quantity' => 'integer'];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
