<?php

namespace App\Services;

use App\Models\AsistenciaJustificacion;
use App\Models\DiaNoLectivo;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;

class CalculadoraDiasHabilesService
{
    /**
     * Cuenta los días hábiles (lunes a viernes, excluyendo días no lectivos / feriados)
     * dentro de un rango de fechas inclusivo.
     */
    public function contarDiasHabiles(
        CarbonInterface|string $fechaInicio,
        CarbonInterface|string $fechaFin,
        int $schoolId,
        int $academicYearId
    ): int {
        $inicioStr = $fechaInicio instanceof CarbonInterface
            ? $fechaInicio->toDateString()
            : Carbon::parse($fechaInicio)->toDateString();

        $finStr = $fechaFin instanceof CarbonInterface
            ? $fechaFin->toDateString()
            : Carbon::parse($fechaFin)->toDateString();

        // Usar UTC para evitar saltos por cambio de hora (DST en Chile en septiembre/abril)
        $inicio = Carbon::createFromFormat('Y-m-d', $inicioStr, 'UTC')->startOfDay();
        $fin = Carbon::createFromFormat('Y-m-d', $finStr, 'UTC')->startOfDay();

        if ($fin->lt($inicio)) {
            return 0;
        }

        $noLectivos = DiaNoLectivo::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)
            ->whereBetween('fecha', [$inicioStr, $finStr])
            ->pluck('fecha')
            ->map(fn (CarbonInterface $fecha): string => $fecha->toDateString())
            ->flip()
            ->all();

        $habiles = 0;

        foreach (CarbonPeriod::create($inicio, $fin) as $dia) {
            if ($dia->isWeekend()) {
                continue;
            }

            if (isset($noLectivos[$dia->toDateString()])) {
                continue;
            }

            $habiles++;
        }

        return $habiles;
    }

    /**
     * Cuenta los días hábiles de un rango que caen dentro de un mes y año específicos.
     */
    public function contarDiasHabilesEnMes(
        CarbonInterface|string $fechaInicio,
        CarbonInterface|string $fechaFin,
        int $anio,
        int $mes,
        int $schoolId,
        int $academicYearId
    ): int {
        $inicioStr = $fechaInicio instanceof CarbonInterface
            ? $fechaInicio->toDateString()
            : Carbon::parse($fechaInicio)->toDateString();

        $finStr = $fechaFin instanceof CarbonInterface
            ? $fechaFin->toDateString()
            : Carbon::parse($fechaFin)->toDateString();

        $inicio = Carbon::createFromFormat('Y-m-d', $inicioStr, 'UTC')->startOfDay();
        $fin = Carbon::createFromFormat('Y-m-d', $finStr, 'UTC')->startOfDay();

        $inicioMes = Carbon::create($anio, $mes, 1, 0, 0, 0, 'UTC')->startOfDay();
        $finMes = $inicioMes->copy()->endOfMonth()->startOfDay();

        $rangoInicio = $inicio->gt($inicioMes) ? $inicio : $inicioMes;
        $rangoFin = $fin->lt($finMes) ? $fin : $finMes;

        if ($rangoFin->lt($rangoInicio)) {
            return 0;
        }

        return $this->contarDiasHabiles($rangoInicio, $rangoFin, $schoolId, $academicYearId);
    }

    /**
     * Verifica si existe otra justificación que se solape con el rango indicado para el mismo estudiante.
     */
    public function tieneSolapamiento(
        int $estudianteId,
        int $schoolId,
        int $academicYearId,
        CarbonInterface|string $fechaInicio,
        CarbonInterface|string $fechaFin,
        ?int $ignorarJustificacionId = null
    ): bool {
        $inicio = $fechaInicio instanceof CarbonInterface
            ? $fechaInicio->toDateString()
            : Carbon::parse($fechaInicio)->toDateString();

        $fin = $fechaFin instanceof CarbonInterface
            ? $fechaFin->toDateString()
            : Carbon::parse($fechaFin)->toDateString();

        return AsistenciaJustificacion::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)
            ->where('estudiante_id', $estudianteId)
            ->when($ignorarJustificacionId !== null, fn ($q) => $q->where('id', '!=', $ignorarJustificacionId))
            ->whereDate('fecha_inicio', '<=', $fin)
            ->whereDate('fecha_fin', '>=', $inicio)
            ->exists();
    }

    /**
     * Recalcula los días hábiles de todas las justificaciones del año académico
     * (útil al agregar o eliminar feriados / días no lectivos).
     */
    public function recalcularJustificaciones(int $schoolId, int $academicYearId): int
    {
        $justificaciones = AsistenciaJustificacion::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)
            ->get();

        $actualizadas = 0;

        foreach ($justificaciones as $justificacion) {
            $nuevoTotal = $this->contarDiasHabiles(
                $justificacion->fecha_inicio,
                $justificacion->fecha_fin,
                $schoolId,
                $academicYearId
            );

            if ($justificacion->dias_habiles !== $nuevoTotal) {
                $justificacion->update(['dias_habiles' => $nuevoTotal]);
                $actualizadas++;
            }
        }

        return $actualizadas;
    }
}
