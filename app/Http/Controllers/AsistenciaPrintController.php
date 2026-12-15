<?php

namespace App\Http\Controllers;

use App\Models\AsistenciaJustificacion;
use App\Models\AsistenciaRegistro;
use App\Models\Curso;
use App\Services\CalculadoraDiasHabilesService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AsistenciaPrintController extends Controller
{
    public function imprimir(Request $request, CalculadoraDiasHabilesService $calculadora): View
    {
        $user = auth()->user();

        if (
            ! $user->hasRole(['superadmin', 'administrador', 'directivo', 'inspector'])
            && ! $user->canAny(['ver-asistencia', 'justificar-asistencia', 'importar-asistencia'])
        ) {
            abort(403, 'No tienes permiso para imprimir reportes de asistencia.');
        }

        $school = $user->currentSchool;
        $academicYear = $school?->academicYears()->where('is_active', true)->first();

        if (! $school || ! $academicYear) {
            abort(404, 'No existe un colegio o año académico activo.');
        }

        $cursoParam = (string) $request->query('curso', 'todos');
        $mesParam = (string) $request->query('mes', '');
        $alertaParam = (string) $request->query('alerta', 'todos');
        $searchParam = trim((string) $request->query('search', ''));
        $sortBy = (string) $request->query('sortBy', 'nro_lista');
        $sortDirection = (string) $request->query('sortDirection', 'asc');

        $cursoSeleccionado = null;
        if ($cursoParam !== '' && $cursoParam !== 'todos' && ctype_digit($cursoParam)) {
            $cursoSeleccionado = Curso::where('school_id', $school->id)->find((int) $cursoParam);
        }

        $registrosQuery = AsistenciaRegistro::withoutGlobalScopes()
            ->where('school_id', $school->id)
            ->where('academic_year_id', $academicYear->id)
            ->with(['estudiante.user', 'estudiante.curso']);

        if ($cursoSeleccionado) {
            $registrosQuery->whereHas('estudiante', fn ($q) => $q->where('curso_id', $cursoSeleccionado->id));
        }

        $registros = $registrosQuery->get();
        $estudianteIds = $registros->pluck('estudiante_id')->all();

        $mes = ($mesParam !== '' && ctype_digit($mesParam) && (int) $mesParam >= 1 && (int) $mesParam <= 12)
            ? (int) $mesParam
            : null;

        $anioNumerico = $academicYear->start_date
            ? (int) $academicYear->start_date->year
            : (preg_match('/\d{4}/', (string) $academicYear->name, $m) ? (int) $m[0] : (int) now('America/Santiago')->year);

        $mesesNombres = [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
            5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
            9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
        ];

        $periodoLabel = $mes !== null
            ? "{$mesesNombres[$mes]} {$anioNumerico}"
            : "Acumulado Anual {$academicYear->name}";

        if ($mes !== null) {
            $inicioMes = Carbon::create($anioNumerico, $mes, 1, 0, 0, 0, 'UTC')->startOfDay();
            $finMes = $inicioMes->copy()->endOfMonth()->startOfDay();
            $diasHabilesMes = $calculadora->contarDiasHabiles($inicioMes, $finMes, $school->id, $academicYear->id);

            $justificacionesMes = AsistenciaJustificacion::withoutGlobalScopes()
                ->where('school_id', $school->id)
                ->where('academic_year_id', $academicYear->id)
                ->whereIn('estudiante_id', $estudianteIds)
                ->whereDate('fecha_inicio', '<=', $finMes->toDateString())
                ->whereDate('fecha_fin', '>=', $inicioMes->toDateString())
                ->get()
                ->groupBy('estudiante_id');

            $filas = $registros
                ->filter(fn (AsistenciaRegistro $reg): bool => $reg->estudiante !== null)
                ->map(function (AsistenciaRegistro $reg) use ($mes, $diasHabilesMes, $justificacionesMes, $calculadora, $anioNumerico, $school, $academicYear): array {
                    $estudiante = $reg->estudiante;
                    $diasJustificados = 0;

                    foreach ($justificacionesMes->get($estudiante->id, collect()) as $just) {
                        $diasJustificados += $calculadora->contarDiasHabilesEnMes(
                            $just->fecha_inicio,
                            $just->fecha_fin,
                            $anioNumerico,
                            $mes,
                            $school->id,
                            $academicYear->id
                        );
                    }

                    $inasistenciasReales = $reg->inasistenciasDelMes($mes);
                    $porcentajeReal = $diasHabilesMes > 0
                        ? round(min(100.0, (max(0, $diasHabilesMes - $inasistenciasReales) / $diasHabilesMes) * 100), 1)
                        : 0.0;
                    $inasistenciaFinal = max(0, $inasistenciasReales - $diasJustificados);
                    $porcentajeFinal = $diasHabilesMes > 0
                        ? round(min(100.0, (max(0, $diasHabilesMes - $inasistenciaFinal) / $diasHabilesMes) * 100), 1)
                        : 0.0;

                    return [
                        'nro_lista' => $reg->nro_lista,
                        'nombre' => $estudiante->nombreCompleto(),
                        'rut' => $estudiante->rutCompleto() ?? 'Sin RUT',
                        'rut_busqueda' => strtoupper(preg_replace('/[.\-\s]/', '', $estudiante->rutCompleto() ?? '')),
                        'curso_nombre' => $estudiante->curso?->nombreCompleto() ?? 'Sin curso',
                        'trabajados' => $diasHabilesMes,
                        'inasistencias_reales' => $inasistenciasReales,
                        'porcentaje_real' => $porcentajeReal,
                        'dias_justificados' => $diasJustificados,
                        'inasistencia_final' => $inasistenciaFinal,
                        'porcentaje' => $porcentajeFinal,
                        'nivel_alerta' => $porcentajeFinal < 85.0 ? 'critica' : ($porcentajeFinal < 90.0 ? 'advertencia' : 'normal'),
                        'ultima_importacion_at' => $reg->ultima_importacion_at,
                    ];
                });
        } else {
            $justificadosPorEstudiante = AsistenciaJustificacion::withoutGlobalScopes()
                ->where('school_id', $school->id)
                ->where('academic_year_id', $academicYear->id)
                ->whereIn('estudiante_id', $estudianteIds)
                ->selectRaw('estudiante_id, SUM(dias_habiles) as total_justificados')
                ->groupBy('estudiante_id')
                ->pluck('total_justificados', 'estudiante_id');

            $filas = $registros
                ->filter(fn (AsistenciaRegistro $reg): bool => $reg->estudiante !== null)
                ->map(function (AsistenciaRegistro $reg) use ($justificadosPorEstudiante): array {
                    $estudiante = $reg->estudiante;
                    $diasJustificados = (int) ($justificadosPorEstudiante->get($estudiante->id) ?? 0);
                    $porcentajeReal = $reg->porcentaje_fc !== null
                        ? round((float) $reg->porcentaje_fc, 1)
                        : $reg->porcentajeFinal(0);
                    $inasistenciaFinal = $reg->inasistenciaFinal($diasJustificados);
                    $porcentajeFinal = $reg->porcentajeFinal($diasJustificados);

                    return [
                        'nro_lista' => $reg->nro_lista,
                        'nombre' => $estudiante->nombreCompleto(),
                        'rut' => $estudiante->rutCompleto() ?? 'Sin RUT',
                        'rut_busqueda' => strtoupper(preg_replace('/[.\-\s]/', '', $estudiante->rutCompleto() ?? '')),
                        'curso_nombre' => $estudiante->curso?->nombreCompleto() ?? 'Sin curso',
                        'trabajados' => $reg->trabajados,
                        'inasistencias_reales' => $reg->inasistencias_reales,
                        'porcentaje_real' => $porcentajeReal,
                        'dias_justificados' => $diasJustificados,
                        'inasistencia_final' => $inasistenciaFinal,
                        'porcentaje' => $porcentajeFinal,
                        'nivel_alerta' => $reg->nivelAlerta($diasJustificados),
                        'ultima_importacion_at' => $reg->ultima_importacion_at,
                    ];
                });
        }

        if ($alertaParam !== 'todos') {
            $filas = $filas->where('nivel_alerta', $alertaParam);
        }

        if ($searchParam !== '') {
            $terminoLower = mb_strtolower($searchParam, 'UTF-8');
            $terminoRut = strtoupper(preg_replace('/[.\-\s]/', '', $searchParam));

            $filas = $filas->filter(function (array $fila) use ($terminoLower, $terminoRut): bool {
                $matchNombre = str_contains(mb_strtolower($fila['nombre'], 'UTF-8'), $terminoLower);
                $matchRut = $terminoRut !== '' && str_contains($fila['rut_busqueda'], $terminoRut);

                return $matchNombre || $matchRut;
            });
        }

        $desc = $sortDirection === 'desc';
        $filas = match ($sortBy) {
            'nombre' => $filas->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE, $desc)->values(),
            'porcentaje' => $desc
                ? $filas->sortByDesc('porcentaje')->values()
                : $filas->sortBy('porcentaje')->values(),
            default => $desc
                ? $filas->sortByDesc(fn (array $f): array => [$f['curso_nombre'], $f['nro_lista'] ?? -1, $f['nombre']])->values()
                : $filas->sortBy(fn (array $f): array => [$f['curso_nombre'], $f['nro_lista'] ?? 9999, $f['nombre']])->values(),
        };

        $ultimaActualizacion = $registros->max('ultima_importacion_at');

        return view('print.asistencia_curso', [
            'school' => $school,
            'academicYear' => $academicYear,
            'cursoSeleccionado' => $cursoSeleccionado,
            'periodoLabel' => $periodoLabel,
            'filas' => $filas,
            'totalCriticos' => $filas->where('nivel_alerta', 'critica')->count(),
            'promedioAsistencia' => $filas->isNotEmpty() ? round((float) $filas->avg('porcentaje'), 1) : 0.0,
            'ultimaActualizacion' => $ultimaActualizacion,
            'alertaParam' => $alertaParam,
        ]);
    }
}
