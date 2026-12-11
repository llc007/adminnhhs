<?php

use App\Models\AsistenciaJustificacion;
use App\Models\AsistenciaRegistro;
use App\Models\Curso;
use App\Models\DiaNoLectivo;
use App\Models\Estudiante;
use App\Services\CalculadoraDiasHabilesService;
use App\Services\ImportarAsistenciaFullcollegeService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Flux\DateRange;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Asistencia y Alertas')] class extends Component
{
    use WithFileUploads;

    // Filtros de la tabla
    public string $search = '';

    public string $cursoSeleccionado = ''; // '' = ninguno seleccionado, 'todos' = todos, o ID de curso

    public string $mesSeleccionado = ''; // '' = acumulado anual, '1'..'12' = mes específico

    public string $filtroAlerta = 'todos'; // todos, critica, advertencia, normal

    public string $sortBy = 'nro_lista'; // nro_lista, nombre, porcentaje

    public string $sortDirection = 'asc'; // asc, desc

    // Modal de importación CSV Fullcollege (soporta uno o varios archivos)
    public bool $modalImportar = false;

    /** @var array<int, mixed> */
    public array $archivosImportacion = [];

    /** @var array<string, mixed>|null */
    public ?array $resumenImportacion = null;

    // Modal de justificaciones por estudiante
    public bool $modalJustificar = false;

    public ?int $estudianteJustificarId = null;

    public ?DateRange $rangoJustificacion = null;

    public string $motivo = 'Licencia médica';

    public string $observaciones = '';

    // Modal de días no lectivos / feriados
    public bool $modalNoLectivos = false;

    public ?DateRange $rangoNoLectivo = null;

    public string $nuevaDescripcionNoLectiva = '';

    public function mount(): void
    {
        if (! $this->puedeVer()) {
            abort(403, 'No tienes permiso para acceder al módulo de asistencia.');
        }

        $this->mesSeleccionado = (string) now('America/Santiago')->month;
    }

    public function sort(string $column): void
    {
        if (! in_array($column, ['nro_lista', 'nombre', 'porcentaje'], true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }
    }

    #[Computed]
    public function debeMostrarTabla(): bool
    {
        return $this->cursoSeleccionado !== '' || trim($this->search) !== '';
    }

    public function puedeVer(): bool
    {
        $user = auth()->user();

        return $user->hasRole(['superadmin', 'administrador', 'directivo', 'inspector'])
            || $user->canAny(['ver-asistencia', 'justificar-asistencia', 'importar-asistencia']);
    }

    public function puedeJustificar(): bool
    {
        $user = auth()->user();

        return $user->hasRole(['superadmin', 'administrador', 'directivo', 'inspector'])
            || $user->can('justificar-asistencia');
    }

    public function puedeImportar(): bool
    {
        $user = auth()->user();

        return $user->hasRole(['superadmin', 'administrador', 'directivo', 'inspector'])
            || $user->can('importar-asistencia');
    }

    #[Computed]
    public function school()
    {
        return auth()->user()->currentSchool;
    }

    #[Computed]
    public function academicYear()
    {
        return $this->school?->academicYears()->where('is_active', true)->first();
    }

    #[Computed]
    public function cursos()
    {
        if (! $this->school) {
            return collect();
        }

        return Curso::where('school_id', $this->school->id)
            ->when($this->academicYear, fn ($q) => $q->where('academic_year_id', $this->academicYear->id))
            ->orderBy('modalidad')
            ->orderBy('nivel')
            ->orderBy('letra')
            ->get();
    }

    /**
     * Filas anuales acumuladas (usadas por las tarjetas KPI anuales y por la tabla cuando se selecciona "Todo el año").
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function filasAnuales()
    {
        if (! $this->school || ! $this->academicYear) {
            return collect();
        }

        $registros = AsistenciaRegistro::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->with(['estudiante.user', 'estudiante.curso'])
            ->get();

        $justificadosPorEstudiante = AsistenciaJustificacion::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->selectRaw('estudiante_id, SUM(dias_habiles) as total_justificados, COUNT(*) as cantidad_justificaciones')
            ->groupBy('estudiante_id')
            ->get()
            ->keyBy('estudiante_id');

        return $registros
            ->filter(fn (AsistenciaRegistro $reg): bool => $reg->estudiante !== null)
            ->map(function (AsistenciaRegistro $reg) use ($justificadosPorEstudiante): array {
                $estudiante = $reg->estudiante;
                $infoJust = $justificadosPorEstudiante->get($estudiante->id);
                $diasJustificados = (int) ($infoJust?->total_justificados ?? 0);
                $cantidadJustificaciones = (int) ($infoJust?->cantidad_justificaciones ?? 0);

                $inasistenciaFinal = $reg->inasistenciaFinal($diasJustificados);
                $porcentajeFinal = $reg->porcentajeFinal($diasJustificados);
                $nivelAlerta = $reg->nivelAlerta($diasJustificados);

                return [
                    'registro_id' => $reg->id,
                    'estudiante_id' => $estudiante->id,
                    'nro_lista' => $reg->nro_lista,
                    'nombre' => $estudiante->nombreCompleto(),
                    'rut' => $estudiante->rutCompleto() ?? 'Sin RUT',
                    'rut_busqueda' => strtoupper(preg_replace('/[.\-\s]/', '', $estudiante->rutCompleto() ?? '')),
                    'curso_id' => $estudiante->curso_id,
                    'curso_nombre' => $estudiante->curso?->nombreCompleto() ?? 'Sin curso',
                    'trabajados' => $reg->trabajados,
                    'inasistencias_reales' => $reg->inasistencias_reales,
                    'dias_justificados' => $diasJustificados,
                    'cantidad_justificaciones' => $cantidadJustificaciones,
                    'inasistencia_final' => $inasistenciaFinal,
                    'porcentaje' => $porcentajeFinal,
                    'nivel_alerta' => $nivelAlerta,
                    'ultima_importacion_at' => $reg->ultima_importacion_at,
                ];
            });
    }

    /**
     * Calcula todas las filas de asistencia del colegio/año activo con sus métricas finales
     * (anual o filtradas por el mes seleccionado).
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function filasBase()
    {
        if (! $this->school || ! $this->academicYear) {
            return collect();
        }

        $mes = $this->mesSeleccionado !== '' ? (int) $this->mesSeleccionado : null;
        if ($mes === null || $mes < 1 || $mes > 12) {
            return $this->filasAnuales;
        }

        $registros = AsistenciaRegistro::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->with(['estudiante.user', 'estudiante.curso'])
            ->get();

        $calculadora = app(CalculadoraDiasHabilesService::class);
        $anioAcademicoNumero = $this->resolverAnioNumerico();

        $inicioMes = Carbon::create($anioAcademicoNumero, $mes, 1)->startOfDay();
        $finMes = $inicioMes->copy()->endOfMonth()->startOfDay();
        $diasHabilesMes = $calculadora->contarDiasHabiles(
            $inicioMes,
            $finMes,
            $this->school->id,
            $this->academicYear->id
        );

        $justificacionesMes = AsistenciaJustificacion::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->whereDate('fecha_inicio', '<=', $finMes->toDateString())
            ->whereDate('fecha_fin', '>=', $inicioMes->toDateString())
            ->get()
            ->groupBy('estudiante_id');

        return $registros
            ->filter(fn (AsistenciaRegistro $reg): bool => $reg->estudiante !== null)
            ->map(function (AsistenciaRegistro $reg) use ($mes, $diasHabilesMes, $justificacionesMes, $calculadora, $anioAcademicoNumero): array {
                $estudiante = $reg->estudiante;
                $listaJust = $justificacionesMes->get($estudiante->id, collect());
                $diasJustificados = 0;
                $cantidadJustificaciones = 0;

                foreach ($listaJust as $just) {
                    $diasEnMes = $calculadora->contarDiasHabilesEnMes(
                        $just->fecha_inicio,
                        $just->fecha_fin,
                        $anioAcademicoNumero,
                        $mes,
                        $this->school->id,
                        $this->academicYear->id
                    );

                    if ($diasEnMes > 0) {
                        $diasJustificados += $diasEnMes;
                        $cantidadJustificaciones++;
                    }
                }

                $inasistenciasReales = $reg->inasistenciasDelMes($mes);
                $inasistenciaFinal = max(0, $inasistenciasReales - $diasJustificados);
                $porcentajeFinal = $diasHabilesMes > 0
                    ? round(min(100.0, (max(0, $diasHabilesMes - $inasistenciaFinal) / $diasHabilesMes) * 100), 1)
                    : 0.0;

                $nivelAlerta = $porcentajeFinal < 85.0
                    ? 'critica'
                    : ($porcentajeFinal < 90.0 ? 'advertencia' : 'normal');

                return [
                    'registro_id' => $reg->id,
                    'estudiante_id' => $estudiante->id,
                    'nro_lista' => $reg->nro_lista,
                    'nombre' => $estudiante->nombreCompleto(),
                    'rut' => $estudiante->rutCompleto() ?? 'Sin RUT',
                    'rut_busqueda' => strtoupper(preg_replace('/[.\-\s]/', '', $estudiante->rutCompleto() ?? '')),
                    'curso_id' => $estudiante->curso_id,
                    'curso_nombre' => $estudiante->curso?->nombreCompleto() ?? 'Sin curso',
                    'trabajados' => $diasHabilesMes,
                    'inasistencias_reales' => $inasistenciasReales,
                    'dias_justificados' => $diasJustificados,
                    'cantidad_justificaciones' => $cantidadJustificaciones,
                    'inasistencia_final' => $inasistenciaFinal,
                    'porcentaje' => $porcentajeFinal,
                    'nivel_alerta' => $nivelAlerta,
                    'ultima_importacion_at' => $reg->ultima_importacion_at,
                ];
            });
    }

    private function resolverAnioNumerico(): int
    {
        if ($this->academicYear?->start_date) {
            return (int) $this->academicYear->start_date->year;
        }

        if ($this->academicYear && preg_match('/\d{4}/', (string) $this->academicYear->name, $matches)) {
            return (int) $matches[0];
        }

        return (int) now('America/Santiago')->year;
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function mesesDisponibles(): array
    {
        return [
            1 => 'Enero',
            2 => 'Febrero',
            3 => 'Marzo',
            4 => 'Abril',
            5 => 'Mayo',
            6 => 'Junio',
            7 => 'Julio',
            8 => 'Agosto',
            9 => 'Septiembre',
            10 => 'Octubre',
            11 => 'Noviembre',
            12 => 'Diciembre',
        ];
    }

    #[Computed]
    public function resumenAlertas(): array
    {
        $filas = $this->filasAnuales;
        $ultimaImportacion = $filas->max('ultima_importacion_at');

        if ($this->cursoSeleccionado !== '' && $this->cursoSeleccionado !== 'todos') {
            $filas = $filas->where('curso_id', (int) $this->cursoSeleccionado);
        }

        return [
            'total' => $filas->count(),
            'critica' => $filas->where('nivel_alerta', 'critica')->count(),
            'advertencia' => $filas->where('nivel_alerta', 'advertencia')->count(),
            'normal' => $filas->where('nivel_alerta', 'normal')->count(),
            'ultima_importacion' => $ultimaImportacion,
        ];
    }

    #[Computed]
    public function filasFiltradas()
    {
        if (! $this->debeMostrarTabla) {
            return collect();
        }

        $filas = $this->filasBase;

        if ($this->cursoSeleccionado !== '' && $this->cursoSeleccionado !== 'todos') {
            $filas = $filas->where('curso_id', (int) $this->cursoSeleccionado);
        }

        if ($this->filtroAlerta !== 'todos') {
            $filas = $filas->where('nivel_alerta', $this->filtroAlerta);
        }

        $termino = trim($this->search);
        if ($termino !== '') {
            $terminoLower = mb_strtolower($termino, 'UTF-8');
            $terminoRut = strtoupper(preg_replace('/[.\-\s]/', '', $termino));

            $filas = $filas->filter(function (array $fila) use ($terminoLower, $terminoRut): bool {
                $matchNombre = str_contains(mb_strtolower($fila['nombre'], 'UTF-8'), $terminoLower);
                $matchRut = $terminoRut !== '' && str_contains($fila['rut_busqueda'], $terminoRut);

                return $matchNombre || $matchRut;
            });
        }

        $desc = $this->sortDirection === 'desc';

        return match ($this->sortBy) {
            'nombre' => $filas->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE, $desc)->values(),
            'porcentaje' => $desc
                ? $filas->sortByDesc('porcentaje')->values()
                : $filas->sortBy('porcentaje')->values(),
            default => $desc
                ? $filas->sortByDesc(fn (array $f): array => [$f['curso_nombre'], $f['nro_lista'] ?? -1, $f['nombre']])->values()
                : $filas->sortBy(fn (array $f): array => [$f['curso_nombre'], $f['nro_lista'] ?? 9999, $f['nombre']])->values(),
        };
    }

    #[Computed]
    public function estudianteJustificar(): ?Estudiante
    {
        if (! $this->estudianteJustificarId) {
            return null;
        }

        return Estudiante::with(['user', 'curso'])->find($this->estudianteJustificarId);
    }

    #[Computed]
    public function justificacionesEstudiante()
    {
        if (! $this->estudianteJustificarId || ! $this->school || ! $this->academicYear) {
            return collect();
        }

        return AsistenciaJustificacion::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->where('estudiante_id', $this->estudianteJustificarId)
            ->with('registradoPor')
            ->orderByDesc('fecha_inicio')
            ->get();
    }

    #[Computed]
    public function diasHabilesCalculados(): int
    {
        if (! $this->rangoJustificacion || ! $this->rangoJustificacion->hasStart() || ! $this->school || ! $this->academicYear) {
            return 0;
        }

        $inicio = $this->rangoJustificacion->start()->toDateString();
        $fin = $this->rangoJustificacion->hasEnd()
            ? $this->rangoJustificacion->end()->toDateString()
            : $inicio;

        return app(CalculadoraDiasHabilesService::class)->contarDiasHabiles(
            $inicio,
            $fin,
            $this->school->id,
            $this->academicYear->id
        );
    }

    #[Computed]
    public function diasNoLectivos()
    {
        if (! $this->school || ! $this->academicYear) {
            return collect();
        }

        return DiaNoLectivo::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->orderBy('fecha')
            ->get();
    }

    public function seleccionarFiltroAlerta(string $nivel): void
    {
        $this->filtroAlerta = $this->filtroAlerta === $nivel ? 'todos' : $nivel;
        $this->mesSeleccionado = '';

        if ($this->cursoSeleccionado === '') {
            $this->cursoSeleccionado = 'todos';
        }
    }

    public function abrirModalImportar(): void
    {
        if (! $this->puedeImportar()) {
            abort(403);
        }

        $this->archivosImportacion = [];
        $this->resumenImportacion = null;
        $this->resetValidation();
        $this->modalImportar = true;
    }

    public function procesarImportacion(): void
    {
        if (! $this->puedeImportar()) {
            abort(403);
        }

        if (! $this->school || ! $this->academicYear) {
            Flux::toast('No existe un año académico activo para este colegio.', variant: 'danger');

            return;
        }

        $this->validate([
            'archivosImportacion' => ['required', 'array', 'min:1'],
            'archivosImportacion.*' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
        ], [
            'archivosImportacion.required' => 'Debes seleccionar al menos un archivo Excel (.xlsx) o CSV de Fullcollege.',
            'archivosImportacion.*.mimes' => 'Cada archivo debe ser un Excel (.xlsx) o CSV (.csv) exportado desde Fullcollege.',
        ]);

        $paths = collect($this->archivosImportacion)
            ->map(fn ($archivo): string => $archivo->getRealPath())
            ->all();

        $resumen = app(ImportarAsistenciaFullcollegeService::class)->importar(
            $paths,
            $this->school->id,
            $this->academicYear->id
        );

        $this->resumenImportacion = $resumen;
        $this->archivosImportacion = [];

        unset($this->filasAnuales, $this->filasBase, $this->filasFiltradas, $this->resumenAlertas);

        if (! empty($resumen['errores'])) {
            Flux::toast('La importación finalizó con advertencias.', variant: 'warning');
        } else {
            Flux::toast("Asistencia actualizada: {$resumen['procesados']} estudiantes procesados.", variant: 'success');
        }
    }

    public function abrirModalJustificar(int $estudianteId): void
    {
        if (! $this->puedeJustificar()) {
            abort(403);
        }

        $this->estudianteJustificarId = $estudianteId;
        $this->rangoJustificacion = null;
        $this->motivo = 'Licencia médica';
        $this->observaciones = '';
        $this->resetValidation();
        $this->modalJustificar = true;
    }

    public function guardarJustificacion(): void
    {
        if (! $this->puedeJustificar()) {
            abort(403);
        }

        if (! $this->school || ! $this->academicYear || ! $this->estudianteJustificarId) {
            return;
        }

        $this->validate([
            'motivo' => ['required', 'string', 'max:120'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ]);

        if (! $this->rangoJustificacion || ! $this->rangoJustificacion->hasStart()) {
            $this->addError('rangoJustificacion', 'Selecciona una fecha o rango de fechas.');

            return;
        }

        $fechaInicio = $this->rangoJustificacion->start()->toDateString();
        $fechaFin = $this->rangoJustificacion->hasEnd()
            ? $this->rangoJustificacion->end()->toDateString()
            : $fechaInicio;

        if ($fechaFin < $fechaInicio) {
            $this->addError('rangoJustificacion', 'La fecha de término debe ser igual o posterior a la fecha de inicio.');

            return;
        }

        $calculadora = app(CalculadoraDiasHabilesService::class);

        if ($calculadora->tieneSolapamiento(
            $this->estudianteJustificarId,
            $this->school->id,
            $this->academicYear->id,
            $fechaInicio,
            $fechaFin
        )) {
            $this->addError('rangoJustificacion', 'Este rango de fechas se solapa con otra justificación ya registrada para el estudiante.');

            return;
        }

        $diasHabiles = $calculadora->contarDiasHabiles(
            $fechaInicio,
            $fechaFin,
            $this->school->id,
            $this->academicYear->id
        );

        if ($diasHabiles <= 0) {
            $this->addError('rangoJustificacion', 'El rango seleccionado no contiene días hábiles (solo fines de semana o días no lectivos).');

            return;
        }

        AsistenciaJustificacion::withoutGlobalScopes()->create([
            'school_id' => $this->school->id,
            'academic_year_id' => $this->academicYear->id,
            'estudiante_id' => $this->estudianteJustificarId,
            'user_id' => auth()->id(),
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
            'dias_habiles' => $diasHabiles,
            'motivo' => trim($this->motivo),
            'observaciones' => trim($this->observaciones) !== '' ? trim($this->observaciones) : null,
        ]);

        $this->rangoJustificacion = null;
        $this->observaciones = '';

        unset($this->justificacionesEstudiante, $this->filasAnuales, $this->filasBase, $this->filasFiltradas, $this->resumenAlertas);

        Flux::toast("Justificación registrada ({$diasHabiles} días hábiles).", variant: 'success');
    }

    public function eliminarJustificacion(int $justificacionId): void
    {
        if (! $this->puedeJustificar() || ! $this->school) {
            abort(403);
        }

        AsistenciaJustificacion::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('id', $justificacionId)
            ->delete();

        unset($this->justificacionesEstudiante, $this->filasAnuales, $this->filasBase, $this->filasFiltradas, $this->resumenAlertas);

        Flux::toast('Justificación eliminada.', variant: 'success');
    }

    public function abrirModalNoLectivos(): void
    {
        if (! $this->puedeImportar()) {
            abort(403);
        }

        $this->rangoNoLectivo = null;
        $this->nuevaDescripcionNoLectiva = '';
        $this->resetValidation();
        $this->modalNoLectivos = true;
    }

    public function agregarDiaNoLectivo(): void
    {
        if (! $this->puedeImportar() || ! $this->school || ! $this->academicYear) {
            abort(403);
        }

        $this->validate([
            'nuevaDescripcionNoLectiva' => ['required', 'string', 'max:150'],
        ], [
            'nuevaDescripcionNoLectiva.required' => 'Ingresa una descripción (ej. Feriado legal, Vacaciones de invierno).',
        ]);

        if (! $this->rangoNoLectivo || ! $this->rangoNoLectivo->hasStart()) {
            $this->addError('rangoNoLectivo', 'Selecciona una fecha o rango de fechas.');

            return;
        }

        $inicioStr = $this->rangoNoLectivo->start()->toDateString();
        $finStr = $this->rangoNoLectivo->hasEnd()
            ? $this->rangoNoLectivo->end()->toDateString()
            : $inicioStr;

        $inicio = Carbon::createFromFormat('Y-m-d', $inicioStr, 'UTC')->startOfDay();
        $fin = Carbon::createFromFormat('Y-m-d', $finStr, 'UTC')->startOfDay();

        if ($fin->lt($inicio)) {
            $this->addError('rangoNoLectivo', 'La fecha de término debe ser igual o posterior a la fecha de inicio.');

            return;
        }

        $descripcion = trim($this->nuevaDescripcionNoLectiva);
        $agregados = 0;

        foreach (CarbonPeriod::create($inicio, $fin) as $dia) {
            if ($dia->isWeekend()) {
                continue;
            }

            DiaNoLectivo::withoutGlobalScopes()->updateOrCreate(
                [
                    'school_id' => $this->school->id,
                    'academic_year_id' => $this->academicYear->id,
                    'fecha' => $dia->toDateString(),
                ],
                [
                    'descripcion' => $descripcion,
                ]
            );

            $agregados++;
        }

        if ($agregados === 0) {
            $this->addError('rangoNoLectivo', 'El rango seleccionado solo contiene fines de semana.');

            return;
        }

        app(CalculadoraDiasHabilesService::class)->recalcularJustificaciones(
            $this->school->id,
            $this->academicYear->id
        );

        $this->rangoNoLectivo = null;
        $this->nuevaDescripcionNoLectiva = '';

        unset($this->diasNoLectivos, $this->filasBase, $this->filasFiltradas, $this->resumenAlertas);

        $mensaje = $agregados === 1
            ? '1 día no lectivo guardado y justificaciones recalculadas.'
            : "{$agregados} días no lectivos guardados y justificaciones recalculadas.";

        Flux::toast($mensaje, variant: 'success');
    }

    public function eliminarDiaNoLectivo(int $diaId): void
    {
        if (! $this->puedeImportar() || ! $this->school || ! $this->academicYear) {
            abort(403);
        }

        DiaNoLectivo::withoutGlobalScopes()
            ->where('school_id', $this->school->id)
            ->where('id', $diaId)
            ->delete();

        app(CalculadoraDiasHabilesService::class)->recalcularJustificaciones(
            $this->school->id,
            $this->academicYear->id
        );

        unset($this->diasNoLectivos, $this->filasBase, $this->filasFiltradas, $this->resumenAlertas);

        Flux::toast('Día no lectivo eliminado y justificaciones recalculadas.', variant: 'success');
    }
};
?>

<div class="space-y-6">
    {{-- Encabezado --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading size="xl">Asistencia y Alertas</flux:heading>
                @if ($this->resumenAlertas['ultima_importacion'])
                    <flux:badge color="zinc" icon="clock" size="sm">
                        Última actualización: {{ $this->resumenAlertas['ultima_importacion']->timezone('America/Santiago')->format('d/m/Y H:i') }}
                    </flux:badge>
                @else
                    <flux:badge color="zinc" icon="clock" size="sm">
                        Sin actualizaciones aún
                    </flux:badge>
                @endif
            </div>
            <flux:subheading class="mt-1">
                Seguimiento de asistencia anual desde Fullcollege, justificaciones de Inspectoría y alertas por baja asistencia.
            </flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($this->puedeImportar())
                <flux:button variant="subtle" icon="calendar-days" wire:click="abrirModalNoLectivos">
                    Días No Lectivos ({{ $this->diasNoLectivos->count() }})
                </flux:button>
                <flux:button variant="primary" icon="arrow-up-tray" wire:click="abrirModalImportar">
                    Importar Fullcollege
                </flux:button>
            @endif
        </div>
    </div>

    @if (! $this->academicYear)
        <flux:callout variant="warning" icon="exclamation-triangle" heading="Sin año académico activo">
            No hay un año académico activo configurado para este colegio. Activa uno para comenzar a gestionar asistencia.
        </flux:callout>
    @else
        {{-- Tarjetas KPI anuales compactas --}}
        <div class="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
            <button
                type="button"
                wire:click="seleccionarFiltroAlerta('todos')"
                class="flex items-center justify-between rounded-lg border px-3.5 py-2.5 text-left transition {{ $filtroAlerta === 'todos' && $mesSeleccionado === '' ? 'border-zinc-900 bg-zinc-50 dark:border-white dark:bg-zinc-800/80' : 'border-zinc-200 bg-white hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:bg-zinc-800/60' }}"
            >
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Evaluados {{ $this->academicYear->name }}</div>
                    <div class="text-[11px] text-zinc-400 dark:text-zinc-500">Acumulado anual</div>
                </div>
                <span class="text-xl font-bold tabular-nums text-zinc-900 dark:text-white">{{ $this->resumenAlertas['total'] }}</span>
            </button>

            <button
                type="button"
                wire:click="seleccionarFiltroAlerta('critica')"
                class="flex items-center justify-between rounded-lg border px-3.5 py-2.5 text-left transition {{ $filtroAlerta === 'critica' ? 'border-red-500 bg-red-50/70 dark:border-red-500 dark:bg-red-950/40' : 'border-red-200/80 bg-white hover:bg-red-50/40 dark:border-red-900/50 dark:bg-zinc-900 dark:hover:bg-red-950/20' }}"
            >
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-red-600 dark:text-red-400">Crítica (&lt; 85%)</div>
                    <div class="text-[11px] text-red-500/80 dark:text-red-400/70">Anual</div>
                </div>
                <span class="text-xl font-bold tabular-nums text-red-700 dark:text-red-300">{{ $this->resumenAlertas['critica'] }}</span>
            </button>

            <button
                type="button"
                wire:click="seleccionarFiltroAlerta('advertencia')"
                class="flex items-center justify-between rounded-lg border px-3.5 py-2.5 text-left transition {{ $filtroAlerta === 'advertencia' ? 'border-amber-500 bg-amber-50/70 dark:border-amber-500 dark:bg-amber-950/40' : 'border-amber-200/80 bg-white hover:bg-amber-50/40 dark:border-amber-900/50 dark:bg-zinc-900 dark:hover:bg-amber-950/20' }}"
            >
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-amber-600 dark:text-amber-400">Seguimiento (85–89.9%)</div>
                    <div class="text-[11px] text-amber-500/80 dark:text-amber-400/70">Anual · Preventivo</div>
                </div>
                <span class="text-xl font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ $this->resumenAlertas['advertencia'] }}</span>
            </button>

            <button
                type="button"
                wire:click="seleccionarFiltroAlerta('normal')"
                class="flex items-center justify-between rounded-lg border px-3.5 py-2.5 text-left transition {{ $filtroAlerta === 'normal' ? 'border-emerald-500 bg-emerald-50/70 dark:border-emerald-500 dark:bg-emerald-950/40' : 'border-emerald-200/80 bg-white hover:bg-emerald-50/40 dark:border-emerald-900/50 dark:bg-zinc-900 dark:hover:bg-emerald-950/20' }}"
            >
                <div>
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-400">Normal (&ge; 90%)</div>
                    <div class="text-[11px] text-emerald-500/80 dark:text-emerald-400/70">Anual · En rango</div>
                </div>
                <span class="text-xl font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ $this->resumenAlertas['normal'] }}</span>
            </button>
        </div>

        {{-- Barra de filtros --}}
        <div class="grid grid-cols-1 gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900 md:grid-cols-12">
            <div class="md:col-span-5">
                <flux:input
                    wire:model.live.debounce.300ms="search"
                    icon="magnifying-glass"
                    placeholder="Buscar por nombre o RUT..."
                    clearable
                />
            </div>

            <div class="md:col-span-3">
                <flux:select wire:model.live="cursoSeleccionado">
                    <flux:select.option value="">Seleccionar curso...</flux:select.option>
                    <flux:select.option value="todos">Todos los cursos</flux:select.option>
                    @foreach ($this->cursos as $curso)
                        <flux:select.option value="{{ $curso->id }}">{{ $curso->nombreCompleto() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="md:col-span-2">
                <flux:select wire:model.live="mesSeleccionado">
                    <flux:select.option value="">Todo el año</flux:select.option>
                    @foreach ($this->mesesDisponibles as $numMes => $nombreMes)
                        <flux:select.option value="{{ $numMes }}">{{ $nombreMes }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="md:col-span-2">
                <flux:select wire:model.live="filtroAlerta">
                    <flux:select.option value="todos">Todas las alertas</flux:select.option>
                    <flux:select.option value="critica">Crítica (&lt; 85%)</flux:select.option>
                    <flux:select.option value="advertencia">Seguimiento (85%–89.9%)</flux:select.option>
                    <flux:select.option value="normal">Normal (&ge; 90%)</flux:select.option>
                </flux:select>
            </div>
        </div>

        {{-- Tabla principal --}}
        <flux:card class="relative overflow-hidden shadow-sm p-0 border border-zinc-200 dark:border-zinc-800">
            <div
                wire:loading.flex
                wire:target="cursoSeleccionado, mesSeleccionado, filtroAlerta, search, sort, seleccionarFiltroAlerta"
                class="absolute inset-0 z-20 items-center justify-center bg-white/75 backdrop-blur-[1px] dark:bg-zinc-900/75"
            >
                <div class="flex items-center gap-2.5 rounded-full border border-zinc-200 bg-white px-4 py-2 text-xs font-medium text-zinc-700 shadow-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                    <flux:icon.loading variant="mini" class="text-zinc-600 dark:text-zinc-300" />
                    <span>Cargando asistencia...</span>
                </div>
            </div>

            @if (! $this->debeMostrarTabla)
                <div class="p-10 text-center">
                    <flux:heading size="lg">Selecciona un curso para comenzar</flux:heading>
                    <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                        Escoge un curso específico, selecciona <strong>Todos los cursos</strong> o busca un estudiante por nombre o RUT.
                    </p>
                </div>
            @elseif ($this->filasFiltradas->isEmpty())
                <div class="p-10 text-center">
                    <flux:heading size="lg">Sin registros de asistencia</flux:heading>
                    <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                        @if ($this->filasBase->isEmpty())
                            Importa el reporte Excel (.xlsx) de Fullcollege para comenzar a visualizar la asistencia y alertas.
                        @else
                            No se encontraron estudiantes que coincidan con los filtros actuales.
                        @endif
                    </p>
                </div>
            @else
                <div class="px-5 py-2 overflow-x-auto">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column
                                class="w-12 text-[11px]"
                                align="center"
                                sortable
                                :sorted="$sortBy === 'nro_lista'"
                                :direction="$sortDirection"
                                wire:click="sort('nro_lista')"
                            >
                                N°
                            </flux:table.column>
                            <flux:table.column
                                class="text-[11px]"
                                sortable
                                :sorted="$sortBy === 'nombre'"
                                :direction="$sortDirection"
                                wire:click="sort('nombre')"
                            >
                                Estudiante
                            </flux:table.column>
                            <flux:table.column class="text-[11px]">RUT</flux:table.column>
                            <flux:table.column class="text-center text-[11px]">Inasistencia Real</flux:table.column>
                            <flux:table.column class="text-center text-[11px]">Días Justificados</flux:table.column>
                            <flux:table.column class="text-center text-[11px]">Inasistencia Final</flux:table.column>
                            <flux:table.column
                                class="text-[11px]"
                                align="center"
                                sortable
                                :sorted="$sortBy === 'porcentaje'"
                                :direction="$sortDirection"
                                wire:click="sort('porcentaje')"
                            >
                                Porcentaje
                            </flux:table.column>
                            <flux:table.column class="text-right text-[11px]">Acciones</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($this->filasFiltradas as $fila)
                                <flux:table.row wire:key="asist-{{ $fila['registro_id'] }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40 transition-colors">
                                    <flux:table.cell class="py-2.5 text-center font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $fila['nro_lista'] ?? '—' }}
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5">
                                        <div class="font-medium text-zinc-900 dark:text-white">{{ $fila['nombre'] }}</div>
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $fila['curso_nombre'] }}</div>
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5 whitespace-nowrap font-mono text-xs text-zinc-700 dark:text-zinc-300">
                                        {{ $fila['rut'] }}
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5 text-center">
                                        <div class="font-semibold text-zinc-900 dark:text-white">{{ $fila['inasistencias_reales'] }}</div>
                                        <div class="text-[11px] text-zinc-500 dark:text-zinc-400">de {{ $fila['trabajados'] }} días</div>
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5 text-center">
                                        @if ($fila['dias_justificados'] > 0)
                                            <flux:badge color="sky" size="sm">
                                                {{ $fila['dias_justificados'] }} {{ $fila['dias_justificados'] === 1 ? 'día' : 'días' }}
                                            </flux:badge>
                                            <div class="mt-0.5 text-[11px] text-zinc-500 dark:text-zinc-400">
                                                {{ $fila['cantidad_justificaciones'] }} {{ $fila['cantidad_justificaciones'] === 1 ? 'registro' : 'registros' }}
                                            </div>
                                        @else
                                            <span class="text-zinc-400">0</span>
                                        @endif
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5 text-center font-semibold text-zinc-900 dark:text-white">
                                        {{ $fila['inasistencia_final'] }}
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5 text-center">
                                        @php
                                            $badgeColor = match ($fila['nivel_alerta']) {
                                                'critica' => 'red',
                                                'advertencia' => 'amber',
                                                default => 'emerald',
                                            };
                                        @endphp
                                        <flux:badge :color="$badgeColor" size="sm">
                                            {{ number_format($fila['porcentaje'], 1) }}%
                                        </flux:badge>
                                    </flux:table.cell>

                                    <flux:table.cell class="py-2.5 text-right">
                                        @if ($this->puedeJustificar())
                                            <flux:button
                                                size="xs"
                                                variant="subtle"
                                                icon="document-check"
                                                wire:click="abrirModalJustificar({{ $fila['estudiante_id'] }})"
                                            >
                                                Justificar
                                            </flux:button>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </flux:card>
    @endif

    {{-- Modal: Importar CSV de Fullcollege --}}
    <flux:modal wire:model="modalImportar" class="max-w-2xl">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Importar Reporte de Asistencia (Fullcollege)</flux:heading>
                <flux:subheading>
                    Sube los archivos Excel (.xlsx) o CSV descargados desde Fullcollege.cl (puedes subir Básica y Media juntos). Las justificaciones ingresadas por Inspectoría se conservarán intactas.
                </flux:subheading>
            </div>

            <div class="rounded-lg border border-sky-200 bg-sky-50/70 p-3.5 text-xs text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/40 dark:text-sky-100 space-y-1">
                <div class="font-semibold">¿Cómo obtener el archivo en Fullcollege?</div>
                <ol class="list-decimal list-inside space-y-0.5 text-sky-800 dark:text-sky-200">
                    <li>Ingresa a <strong>Informes Académicos → 03 Inasistencias</strong>.</li>
                    <li>En <strong>Informe</strong>, selecciona <strong>Inasistencia Acumulada X Curso</strong>.</li>
                    <li>Activa <strong>Código Enseñanza</strong> y escoge <strong>Básica</strong> o <strong>Media</strong>, luego haz clic en <strong>Exportar</strong>.</li>
                </ol>
            </div>

            <form wire:submit="procesarImportacion" class="space-y-4">
                <div>
                    <label class="block text-sm font-medium text-zinc-700 dark:text-zinc-300 mb-2">
                        Archivos Excel (.xlsx) o CSV (.csv)
                    </label>
                    <input
                        type="file"
                        wire:model="archivosImportacion"
                        multiple
                        accept=".xlsx,.csv,.txt"
                        class="block w-full rounded-lg border border-zinc-300 bg-white p-2.5 text-sm text-zinc-900 file:mr-4 file:rounded-md file:border-0 file:bg-zinc-900 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-white hover:file:bg-zinc-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-100"
                    />
                    @error('archivosImportacion')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                    @error('archivosImportacion.*')
                        <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>

                <div wire:loading wire:target="archivosImportacion" class="text-xs text-zinc-500">
                    Subiendo archivo(s)...
                </div>

                @if ($resumenImportacion)
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-4 text-sm dark:border-zinc-700 dark:bg-zinc-800/60 space-y-2">
                        <div class="font-semibold text-zinc-900 dark:text-white">Resultado de la importación</div>
                        <div class="grid grid-cols-3 gap-2 text-xs">
                            <div class="rounded bg-white p-2 dark:bg-zinc-900">
                                <span class="text-zinc-500">Procesados:</span>
                                <strong class="ml-1">{{ $resumenImportacion['procesados'] }}</strong>
                            </div>
                            <div class="rounded bg-white p-2 dark:bg-zinc-900">
                                <span class="text-zinc-500">Nuevos:</span>
                                <strong class="ml-1">{{ $resumenImportacion['creados'] }}</strong>
                            </div>
                            <div class="rounded bg-white p-2 dark:bg-zinc-900">
                                <span class="text-zinc-500">Actualizados:</span>
                                <strong class="ml-1">{{ $resumenImportacion['actualizados'] }}</strong>
                            </div>
                        </div>

                        @if (! empty($resumenImportacion['errores']))
                            <div class="mt-2 rounded bg-red-50 p-2 text-xs text-red-700 dark:bg-red-950/40 dark:text-red-300">
                                @foreach ($resumenImportacion['errores'] as $err)
                                    <div>• {{ $err }}</div>
                                @endforeach
                            </div>
                        @endif

                        @if (! empty($resumenImportacion['no_encontrados']))
                            <div class="mt-2">
                                <div class="text-xs font-medium text-amber-700 dark:text-amber-300">
                                    RUN no encontrados en el colegio ({{ count($resumenImportacion['no_encontrados']) }}):
                                </div>
                                <div class="mt-1 max-h-32 overflow-y-auto rounded bg-white p-2 text-xs dark:bg-zinc-900 space-y-1">
                                    @foreach ($resumenImportacion['no_encontrados'] as $nf)
                                        <div class="flex justify-between gap-2 text-zinc-600 dark:text-zinc-300">
                                            <span class="font-mono">{{ $nf['run'] }}</span>
                                            <span class="truncate">{{ $nf['alumno'] }}</span>
                                            <span class="text-zinc-400">{{ $nf['curso'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                @endif

                <div class="flex justify-end gap-2 pt-2">
                    <flux:button variant="ghost" wire:click="$set('modalImportar', false)">Cerrar</flux:button>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled">
                        Importar ahora
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    {{-- Modal: Justificar días de inasistencia --}}
    <flux:modal wire:model="modalJustificar" class="max-w-2xl">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Justificar Inasistencias</flux:heading>
                @if ($this->estudianteJustificar)
                    <flux:subheading>
                        {{ $this->estudianteJustificar->nombreCompleto() }}
                        · {{ $this->estudianteJustificar->rutCompleto() }}
                        · {{ $this->estudianteJustificar->curso?->nombreCompleto() ?? 'Sin curso' }}
                    </flux:subheading>
                @endif
            </div>

            <form wire:submit="guardarJustificacion" class="space-y-4 rounded-lg border border-zinc-200 bg-zinc-50/70 p-4 dark:border-zinc-700 dark:bg-zinc-800/40">
                <flux:date-picker
                    mode="range"
                    wire:model.live="rangoJustificacion"
                    label="Fecha o rango de fechas"
                    placeholder="Selecciona un día o rango de fechas..."
                    clearable
                />

                @if ($rangoJustificacion && $rangoJustificacion->hasStart())
                    <div class="flex items-center justify-between rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200">
                        <span>Días hábiles calculados (excluyendo fines de semana y feriados):</span>
                        <span class="text-sm font-bold">{{ $this->diasHabilesCalculados }} {{ $this->diasHabilesCalculados === 1 ? 'día' : 'días' }}</span>
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <flux:select label="Motivo" wire:model="motivo">
                        <flux:select.option value="Licencia médica">Licencia médica</flux:select.option>
                        <flux:select.option value="Certificado médico">Certificado médico</flux:select.option>
                        <flux:select.option value="Trámite familiar">Trámite familiar</flux:select.option>
                        <flux:select.option value="Viaje autorizado">Viaje autorizado</flux:select.option>
                        <flux:select.option value="Representación escolar">Representación escolar</flux:select.option>
                        <flux:select.option value="Otro">Otro</flux:select.option>
                    </flux:select>

                    <flux:input label="Observaciones (opcional)" wire:model="observaciones" placeholder="Ej. Licencia folio #12345" />
                </div>

                <div class="flex justify-end">
                    <flux:button type="submit" variant="primary" size="sm" icon="plus">
                        Agregar Justificación
                    </flux:button>
                </div>
            </form>

            {{-- Historial de justificaciones del estudiante --}}
            <div class="space-y-2">
                <div class="text-sm font-semibold text-zinc-900 dark:text-white">
                    Justificaciones registradas ({{ $this->justificacionesEstudiante->sum('dias_habiles') }} días hábiles en total)
                </div>

                @if ($this->justificacionesEstudiante->isEmpty())
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Este estudiante aún no tiene días justificados en este año académico.</p>
                @else
                    <div class="max-h-60 divide-y divide-zinc-200 overflow-y-auto rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                        @foreach ($this->justificacionesEstudiante as $just)
                            <div wire:key="just-{{ $just->id }}" class="flex items-center justify-between gap-3 p-3 text-xs">
                                <div>
                                    <div class="font-medium text-zinc-900 dark:text-white">
                                        {{ $just->fecha_inicio->format('d/m/Y') }} – {{ $just->fecha_fin->format('d/m/Y') }}
                                        <flux:badge color="sky" size="sm" class="ml-1">{{ $just->dias_habiles }} {{ $just->dias_habiles === 1 ? 'día hábil' : 'días hábiles' }}</flux:badge>
                                    </div>
                                    <div class="mt-0.5 text-zinc-500 dark:text-zinc-400">
                                        {{ $just->motivo }}
                                        @if ($just->observaciones)
                                            · {{ $just->observaciones }}
                                        @endif
                                        @if ($just->registradoPor)
                                            · Por {{ $just->registradoPor->name }}
                                        @endif
                                    </div>
                                </div>

                                <flux:button
                                    size="xs"
                                    variant="ghost"
                                    icon="trash"
                                    wire:click="eliminarJustificacion({{ $just->id }})"
                                    wire:confirm="¿Eliminar esta justificación?"
                                />
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="flex justify-end">
                <flux:button variant="ghost" wire:click="$set('modalJustificar', false)">Cerrar</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Modal: Días No Lectivos / Feriados --}}
    <flux:modal wire:model="modalNoLectivos" class="max-w-xl">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Días No Lectivos y Feriados</flux:heading>
                <flux:subheading>
                    Las fechas registradas aquí se excluyen automáticamente al calcular los días hábiles de cualquier justificación.
                </flux:subheading>
            </div>

            <form wire:submit="agregarDiaNoLectivo" class="space-y-3">
                <flux:date-picker
                    mode="range"
                    wire:model="rangoNoLectivo"
                    label="Fecha o rango de fechas"
                    placeholder="Selecciona un día o rango (ej. Vacaciones de invierno)..."
                    clearable
                />

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-12 items-end">
                    <div class="sm:col-span-9">
                        <flux:input label="Descripción" wire:model="nuevaDescripcionNoLectiva" placeholder="Ej. Vacaciones de invierno, Día del Trabajo" required />
                    </div>
                    <div class="sm:col-span-3">
                        <flux:button type="submit" variant="primary" class="w-full">Agregar</flux:button>
                    </div>
                </div>
            </form>

            @if ($this->diasNoLectivos->isEmpty())
                <p class="text-xs text-zinc-500 dark:text-zinc-400">No hay feriados ni días no lectivos configurados para este año académico.</p>
            @else
                <div class="max-h-64 divide-y divide-zinc-200 overflow-y-auto rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                    @foreach ($this->diasNoLectivos as $dia)
                        <div wire:key="no-lectivo-{{ $dia->id }}" class="flex items-center justify-between px-3 py-2 text-xs">
                            <div>
                                <span class="font-mono font-semibold text-zinc-900 dark:text-white">{{ $dia->fecha->format('d/m/Y') }}</span>
                                <span class="ml-2 text-zinc-600 dark:text-zinc-300">{{ $dia->descripcion }}</span>
                            </div>
                            <flux:button size="xs" variant="ghost" icon="trash" wire:click="eliminarDiaNoLectivo({{ $dia->id }})" />
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="flex justify-end">
                <flux:button variant="ghost" wire:click="$set('modalNoLectivos', false)">Cerrar</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
