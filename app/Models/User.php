<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'branch_id',
        'pin',
        'show_kpis',
        'dashboard_widgets',
        'active',
        // Cédula profesional y firma digitalizada del médico (se estampan en el PDF de resultados)
        'professional_id',
        'signature_path',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // El PIN identifica al cobrador en POS: no debe viajar en serializaciones masivas
        // (p. ej. la lista de usuarios de Catálogos). Settings lo proyecta explícitamente
        // solo para el admin.
        'pin',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'show_kpis' => 'boolean',
            'dashboard_widgets' => 'array',
            'active' => 'boolean',
        ];
    }

    /**
     * Notificación de restablecimiento de contraseña en español
     * (reemplaza la plantilla en inglés del framework).
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * ¿El usuario puede ver TODAS las unidades? (permiso de la matriz Roles y Plantillas:
     * scope.todas_unidades). Si no, queda casado a su unidad.
     */
    public function seesAllBranches(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.todas_unidades');
    }

    /**
     * Hospital Escuela: ¿ve TODOS los procedimientos o solo los que tiene asignados como radiólogo?
     * (permiso scope.todos_estudios). Maestro/residente/admin lo tienen por línea base.
     */
    public function seesAllStudies(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.todos_estudios');
    }

    /** ¿Es residente del Hospital Escuela? */
    public function isResident(): bool
    {
        return $this->role === \App\Enums\UserRole::RADIOLOGO_RESIDENTE;
    }

    public function residentProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ResidentProfile::class);
    }

    public function residentStat(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ResidentStat::class);
    }

    /**
     * Unidad efectiva para filtrar datos. Fuente única del scoping por sucursal:
     *  - ve todas → respeta lo pedido en el selector (null = todas).
     *  - no ve todas → forzado a SU unidad (ignora lo pedido).
     */
    public function scopedBranch(mixed $requested = null): ?int
    {
        if (! $this->seesAllBranches()) {
            // Casado a su unidad. Si NO tiene unidad asignada y NO ve todas, queda sin alcance:
            // devuelve -1 (ninguna fila tiene branch_id -1) → no ve nada hasta asignarle unidad
            // o el permiso "Ver todas las unidades". Endurecimiento de seguridad.
            return $this->branch_id ?? -1;
        }

        return ($requested === null || $requested === '') ? null : (int) $requested;
    }

    /**
     * ¿Alcanza un registro de esa unidad? Mismo criterio que scopedBranch(): quien ve todas las unidades
     * alcanza cualquiera; los demás, solo la suya (sin unidad asignada, ninguna; un registro sin unidad,
     * solo quien ve todas).
     */
    public function reachesBranch(?int $branchId): bool
    {
        $scope = $this->scopedBranch();

        return $scope === null || ($branchId !== null && (int) $branchId === $scope);
    }

    public function technicianStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'technician_id');
    }

    public function radiologistStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'radiologist_id');
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    public function paymentsCollected(): HasMany
    {
        return $this->hasMany(Payment::class, 'collected_by');
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(IncomeEntry::class);
    }

    public function expenseEntries(): HasMany
    {
        return $this->hasMany(ExpenseEntry::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** Pacientes que este usuario sigue de cerca (Seguimientos Activos). */
    public function pinnedPatients(): HasMany
    {
        return $this->hasMany(UserPinnedPatient::class);
    }
}
