<?php

namespace App\Models;

use App\Models\Traits\BelongsToSchool;
use Database\Factories\AsistenciaJustificacionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'school_id',
    'academic_year_id',
    'estudiante_id',
    'user_id',
    'fecha_inicio',
    'fecha_fin',
    'dias_habiles',
    'motivo',
    'observaciones',
])]
class AsistenciaJustificacion extends Model
{
    use BelongsToSchool;

    /** @use HasFactory<AsistenciaJustificacionFactory> */
    use HasFactory;

    protected $table = 'asistencia_justificaciones';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'date',
            'fecha_fin' => 'date',
            'dias_habiles' => 'integer',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(Estudiante::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
