<?php

namespace App\Models;

use App\Models\Traits\BelongsToSchool;
use Database\Factories\AsistenciaRegistroFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'school_id',
    'academic_year_id',
    'estudiante_id',
    'fullcollege_id',
    'nro_lista',
    'trabajados',
    'inasistencias_reales',
    'mes_1',
    'mes_2',
    'mes_3',
    'mes_4',
    'mes_5',
    'mes_6',
    'mes_7',
    'mes_8',
    'mes_9',
    'mes_10',
    'mes_11',
    'mes_12',
    'porcentaje_fc',
    'ultima_importacion_at',
])]
class AsistenciaRegistro extends Model
{
    use BelongsToSchool;

    /** @use HasFactory<AsistenciaRegistroFactory> */
    use HasFactory;

    protected $table = 'asistencia_registros';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nro_lista' => 'integer',
            'trabajados' => 'integer',
            'inasistencias_reales' => 'integer',
            'mes_1' => 'integer',
            'mes_2' => 'integer',
            'mes_3' => 'integer',
            'mes_4' => 'integer',
            'mes_5' => 'integer',
            'mes_6' => 'integer',
            'mes_7' => 'integer',
            'mes_8' => 'integer',
            'mes_9' => 'integer',
            'mes_10' => 'integer',
            'mes_11' => 'integer',
            'mes_12' => 'integer',
            'porcentaje_fc' => 'float',
            'ultima_importacion_at' => 'datetime',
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

    /**
     * Obtiene las inasistencias reales de un mes específico (1 a 12).
     */
    public function inasistenciasDelMes(int $mes): int
    {
        if ($mes < 1 || $mes > 12) {
            return 0;
        }

        return (int) ($this->{"mes_{$mes}"} ?? 0);
    }

    /**
     * Calcula la inasistencia final descontando días justificados (mínimo 0).
     */
    public function inasistenciaFinal(int $diasJustificados = 0): int
    {
        return max(0, $this->inasistencias_reales - max(0, $diasJustificados));
    }

    /**
     * Calcula el porcentaje final de asistencia (0.0 a 100.0).
     */
    public function porcentajeFinal(int $diasJustificados = 0): float
    {
        if ($this->trabajados <= 0) {
            return 0.0;
        }

        // Caso borde Fullcollege: alumno recién ingresado con 1 día trabajado, total vacío y 0% asistencia
        if (
            $this->inasistencias_reales === 0
            && $this->porcentaje_fc !== null
            && $this->porcentaje_fc === 0.0
            && $diasJustificados === 0
        ) {
            return 0.0;
        }

        $inasistenciaFinal = $this->inasistenciaFinal($diasJustificados);
        $asistidos = max(0, $this->trabajados - $inasistenciaFinal);

        return round(min(100.0, ($asistidos / $this->trabajados) * 100), 1);
    }

    /**
     * Determina el nivel de alerta según el porcentaje final de asistencia.
     * - 'critica': < 85% (riesgo repitencia MINEDUC)
     * - 'advertencia': >= 85% y < 90%
     * - 'normal': >= 90%
     */
    public function nivelAlerta(int $diasJustificados = 0): string
    {
        $porcentaje = $this->porcentajeFinal($diasJustificados);

        if ($porcentaje < 85.0) {
            return 'critica';
        }

        if ($porcentaje < 90.0) {
            return 'advertencia';
        }

        return 'normal';
    }
}
