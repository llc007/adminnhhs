<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable([
    'user_id', 'school_id', 'curso_id',
    'nombres_csv', 'rut_numero', 'rut_dv', 'email', 'estado', 'fecha_retiro',
    'fecha_nacimiento', 'genero',
    'apoderado_nombres', 'apoderado_apellido_pat', 'apoderado_apellido_mat',
    'apoderado_rut_numero', 'apoderado_rut_dv',
    'apoderado_email', 'apoderado_telefono', 'apoderado_parentesco', 'apoderado_domicilio',
    'vinculado_en',
])]
class Estudiante extends Model
{
    use HasFactory;

    /**
     * Get the student's initials.
     */
    public function initials(): string
    {
        if ($this->user) {
            return $this->user->initials();
        }

        if (! $this->nombres_csv) {
            return '??';
        }

        $parts = array_filter(explode(' ', trim($this->nombres_csv)));

        return Str::of(implode(' ', $parts))
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }

    /**
     * Get the student's avatar URL from user account if linked.
     */
    public function getAvatarAttribute(): ?string
    {
        return $this->user?->avatar;
    }

    /**
     * The "booted" method of the model.
     */
    protected static function booted(): void
    {
        static::saving(function (Estudiante $estudiante) {
            if ($estudiante->nombres_csv) {
                $estudiante->nombres_csv = mb_strtoupper($estudiante->nombres_csv, 'UTF-8');
            }
            if ($estudiante->apoderado_nombres) {
                $estudiante->apoderado_nombres = mb_strtoupper($estudiante->apoderado_nombres, 'UTF-8');
            }
            if ($estudiante->apoderado_apellido_pat) {
                $estudiante->apoderado_apellido_pat = mb_strtoupper($estudiante->apoderado_apellido_pat, 'UTF-8');
            }
            if ($estudiante->apoderado_apellido_mat) {
                $estudiante->apoderado_apellido_mat = mb_strtoupper($estudiante->apoderado_apellido_mat, 'UTF-8');
            }
            if ($estudiante->apoderado_domicilio) {
                $estudiante->apoderado_domicilio = mb_strtoupper($estudiante->apoderado_domicilio, 'UTF-8');
            }
        });
    }

    /**
     * Get the user account associated with this student.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the school this student belongs to.
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /**
     * Get the course this student is enrolled in.
     */
    public function curso(): BelongsTo
    {
        return $this->belongsTo(Curso::class);
    }

    /**
     * Get the student's full name (from their user account, or fallback to CSV data).
     */
    public function nombreCompleto(): string
    {
        return $this->user ? $this->user->nombreCompleto() : ($this->nombres_csv ?? 'Sin Nombre');
    }

    /**
     * Get the student's full RUT formatted.
     */
    public function rutCompleto(): ?string
    {
        if (! $this->rut_numero) {
            return null;
        }

        $numero = number_format((int) $this->rut_numero, 0, ',', '.');

        return $numero.'-'.($this->rut_dv ?? '');
    }

    /**
     * Get the apoderado's full RUT formatted (e.g. 12.345.678-K).
     */
    public function apoderadoRutCompleto(): ?string
    {
        if (! $this->apoderado_rut_numero) {
            return null;
        }

        $numero = number_format((int) $this->apoderado_rut_numero, 0, ',', '.');

        return $numero.'-'.($this->apoderado_rut_dv ?? '');
    }

    /**
     * Get the apoderado's full name without duplicating last names if already included in nombres.
     */
    public function apoderadoNombreCompleto(): string
    {
        $nombres = trim($this->apoderado_nombres ?? '');
        $pat = trim($this->apoderado_apellido_pat ?? '');
        $mat = trim($this->apoderado_apellido_mat ?? '');

        if ($nombres === '') {
            return trim("{$pat} {$mat}");
        }

        if ($pat !== '' && str_contains(mb_strtoupper($nombres, 'UTF-8'), mb_strtoupper($pat, 'UTF-8'))) {
            return $nombres;
        }

        return trim("{$nombres} {$pat} {$mat}");
    }

    /**
     * Scope a query to only include active students.
     */
    public function scopeActivos($query)
    {
        return $query->where(function ($q) {
            $q->where('estado', 'activo')
                ->orWhereNull('estado');
        });
    }

    /**
     * Get all atrasos for this student.
     */
    public function atrasos(): HasMany
    {
        return $this->hasMany(Atraso::class);
    }

    /**
     * Get attendance records imported from Fullcollege for this student.
     */
    public function asistenciaRegistros(): HasMany
    {
        return $this->hasMany(AsistenciaRegistro::class);
    }

    /**
     * Get attendance justifications registered for this student.
     */
    public function asistenciaJustificaciones(): HasMany
    {
        return $this->hasMany(AsistenciaJustificacion::class);
    }

    /**
     * Get the count of atrasos in the current month.
     */
    public function atrasosMesActualCount(): int
    {
        $now = now('America/Santiago');

        return $this->atrasos()
            ->whereYear('fecha', $now->year)
            ->whereMonth('fecha', $now->month)
            ->count();
    }
}
