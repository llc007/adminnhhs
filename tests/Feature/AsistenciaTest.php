<?php

use App\Models\AsistenciaJustificacion;
use App\Models\AsistenciaRegistro;
use App\Models\DiaNoLectivo;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\CalculadoraDiasHabilesService;
use App\Services\ImportarAsistenciaFullcollegeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * @return array{0: User, 1: int, 2: int, 3: int, 4: Estudiante, 5: Estudiante}
 */
function setupAsistenciaEnvironment(string $role = 'inspector'): array
{
    $user = User::factory()->create();

    $schoolId = DB::table('schools')->insertGetId([
        'name' => 'Colegio Test Asistencia',
        'domain' => uniqid('asist-').'.cl',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $academicYearId = DB::table('academic_years')->insertGetId([
        'school_id' => $schoolId,
        'name' => '2026',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $cursoId = DB::table('cursos')->insertGetId([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'nivel' => 1,
        'modalidad' => 'basica',
        'letra' => 'A',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user->update(['current_school_id' => $schoolId]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);
    Role::findOrCreate($role, 'web');
    $user->syncRolesForSchool($schoolId, [$role]);

    $estudianteUno = Estudiante::create([
        'school_id' => $schoolId,
        'curso_id' => $cursoId,
        'nombres_csv' => 'BOBES CASTRO SIMON',
        'rut_numero' => '27223229',
        'rut_dv' => '6',
        'estado' => 'activo',
    ]);

    $estudianteDos = Estudiante::create([
        'school_id' => $schoolId,
        'curso_id' => $cursoId,
        'nombres_csv' => 'ACOSTA MORALES YUDITH',
        'rut_numero' => '28234386',
        'rut_dv' => 'K',
        'estado' => 'activo',
    ]);

    return [$user, $schoolId, $academicYearId, $cursoId, $estudianteUno, $estudianteDos];
}

test('inspector can access asistencia index page and unauthorized docente receives 403', function () {
    [$inspector] = setupAsistenciaEnvironment('inspector');

    $this->actingAs($inspector)
        ->get(route('asistencia.index'))
        ->assertOk()
        ->assertSee('Asistencia y Alertas');

    [$docente] = setupAsistenciaEnvironment('docente');

    $this->actingAs($docente)
        ->get(route('asistencia.index'))
        ->assertForbidden();
});

test('import service parses fullcollege csv including empty total, lowercase k and unknown runs', function () {
    [$user, $schoolId, $academicYearId, $cursoId, $estudianteUno, $estudianteDos] = setupAsistenciaEnvironment('inspector');

    $estudianteNuevo = Estudiante::create([
        'school_id' => $schoolId,
        'curso_id' => $cursoId,
        'nombres_csv' => 'SOSSA SOSSA JHEDRITH',
        'rut_numero' => '26845030',
        'rut_dv' => '0',
        'estado' => 'activo',
    ]);

    $csv = implode("\n", [
        'ID,nrolista,run,Curso,alumno,telefono,comuna,mes1,mes2,mes3,mes4,mes5,mes6,mes7,mes8,mes9,mes10,mes11,mes12,total,trabajados,inasistencia,asistencia',
        '27445,5,27223229-6,1 BASICO A (110),Bobes Castro Simon,,Antofagasta,0,0,2,1,1,2,4,3,7,5,1,0,26,162,16%,84%',
        '27194,3,28234386-k,2 BÁSICO B (110),Acosta Morales Yudith,,Antofagasta,0,0,0,0,0,0,0,0,0,0,0,0,,162,0%,100%',
        '27868,46,26845030-0,1 BASICO B (110),Sossa Sossa Jhedrith,954568901,Antofagasta,0,0,0,0,0,0,0,0,0,0,0,0,,1,100%,0%',
        '99999,99,11111111-1,1 BASICO A (110),No Existe Alumno,,Antofagasta,0,0,1,0,0,0,0,0,0,0,0,0,1,162,1%,99%',
    ]);

    $tmpPath = tempnam(sys_get_temp_dir(), 'fc_csv_');
    file_put_contents($tmpPath, $csv);

    try {
        $service = app(ImportarAsistenciaFullcollegeService::class);
        $resumen = $service->importar($tmpPath, $schoolId, $academicYearId);
    } finally {
        @unlink($tmpPath);
    }

    expect($resumen['procesados'])->toBe(3)
        ->and($resumen['creados'])->toBe(3)
        ->and($resumen['actualizados'])->toBe(0)
        ->and($resumen['no_encontrados'])->toHaveCount(1)
        ->and($resumen['no_encontrados'][0]['run'])->toBe('11111111-1');

    $regUno = AsistenciaRegistro::withoutGlobalScopes()->where('estudiante_id', $estudianteUno->id)->first();
    $regDos = AsistenciaRegistro::withoutGlobalScopes()->where('estudiante_id', $estudianteDos->id)->first();
    $regNuevo = AsistenciaRegistro::withoutGlobalScopes()->where('estudiante_id', $estudianteNuevo->id)->first();

    expect($regUno->inasistencias_reales)->toBe(26)
        ->and($regUno->trabajados)->toBe(162)
        ->and($regUno->porcentajeFinal(0))->toBe(84.0)
        ->and($regUno->nivelAlerta(0))->toBe('critica')
        ->and($regDos->inasistencias_reales)->toBe(0)
        ->and($regDos->porcentajeFinal(0))->toBe(100.0)
        ->and($regDos->nivelAlerta(0))->toBe('normal')
        ->and($regNuevo->porcentajeFinal(0))->toBe(0.0);
});

test('business days calculator excludes weekends and non-school holidays', function () {
    [, $schoolId, $academicYearId] = setupAsistenciaEnvironment('inspector');

    // Lunes 2026-05-18 a Domingo 2026-05-24 tiene 5 días hábiles (Lun-Vie)
    // Agregamos Jueves 21 de Mayo como feriado -> deben quedar 4 días hábiles
    DiaNoLectivo::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'fecha' => '2026-05-21',
        'descripcion' => 'Día de las Glorias Navales',
    ]);

    $calc = app(CalculadoraDiasHabilesService::class);

    expect($calc->contarDiasHabiles('2026-05-18', '2026-05-24', $schoolId, $academicYearId))->toBe(4)
        ->and($calc->contarDiasHabiles('2026-05-23', '2026-05-24', $schoolId, $academicYearId))->toBe(0);
});

test('inspector can upload csv, register date range justification and see updated final attendance and alert level', function () {
    [$user, $schoolId, $academicYearId, , $estudianteUno] = setupAsistenciaEnvironment('inspector');

    $this->actingAs($user);

    $csv = implode("\n", [
        'ID,nrolista,run,Curso,alumno,telefono,comuna,mes1,mes2,mes3,mes4,mes5,mes6,mes7,mes8,mes9,mes10,mes11,mes12,total,trabajados,inasistencia,asistencia',
        '27445,5,27223229-6,1 BASICO A (110),Bobes Castro Simon,,Antofagasta,0,0,2,1,1,2,4,3,7,5,1,0,26,162,16%,84%',
    ]);

    $file = UploadedFile::fake()->createWithContent('fullcollege.csv', $csv);

    $component = Livewire::test('pages::asistencia.index')
        ->assertSet('cursoSeleccionado', '')
        ->assertSet('mesSeleccionado', (string) now('America/Santiago')->month)
        ->call('abrirModalImportar')
        ->set('archivosImportacion', [$file])
        ->call('procesarImportacion')
        ->assertHasNoErrors();

    // Por defecto sin curso seleccionado, la tabla no carga registros
    expect($component->get('filasFiltradas'))->toHaveCount(0);

    // Al seleccionar "Todos los cursos" y "Todo el año": 26 faltas de 162 -> 84.0% (critica) y nro_lista = 5
    $component->set('cursoSeleccionado', 'todos')
        ->set('mesSeleccionado', '');

    $filas = $component->get('filasFiltradas');
    expect($filas)->toHaveCount(1)
        ->and($filas[0]['nro_lista'])->toBe(5)
        ->and($filas[0]['inasistencias_reales'])->toBe(26)
        ->and($filas[0]['dias_justificados'])->toBe(0)
        ->and($filas[0]['inasistencia_final'])->toBe(26)
        ->and($filas[0]['porcentaje'])->toBe(84.0)
        ->and($filas[0]['nivel_alerta'])->toBe('critica');

    // Inspectora justifica del Lunes 2026-06-01 al Viernes 2026-06-05 (5 días hábiles) usando Flux DateRange
    $component->call('abrirModalJustificar', $estudianteUno->id)
        ->set('rangoJustificacion', ['start' => '2026-06-01', 'end' => '2026-06-05'])
        ->set('motivo', 'Licencia médica')
        ->assertSet('diasHabilesCalculados', 5)
        ->call('guardarJustificacion')
        ->assertHasNoErrors();

    // Ahora: 26 - 5 = 21 inasistencias finales -> (162 - 21) / 162 = 87.0% (advertencia)
    $filasActualizadas = $component->get('filasFiltradas');
    expect($filasActualizadas[0]['dias_justificados'])->toBe(5)
        ->and($filasActualizadas[0]['inasistencia_final'])->toBe(21)
        ->and($filasActualizadas[0]['porcentaje'])->toBe(87.0)
        ->and($filasActualizadas[0]['nivel_alerta'])->toBe('advertencia');

    // Intentar solapar fechas debe dar error
    $component->set('rangoJustificacion', ['start' => '2026-06-04', 'end' => '2026-06-08'])
        ->call('guardarJustificacion')
        ->assertHasErrors(['rangoJustificacion']);

    // Agregar un feriado dentro del rango ya justificado (Miércoles 2026-06-03) usando Flux DateRange debe recalcular a 4 días hábiles
    $component->call('abrirModalNoLectivos')
        ->set('rangoNoLectivo', ['start' => '2026-06-03', 'end' => '2026-06-03'])
        ->set('nuevaDescripcionNoLectiva', 'Día de prueba no lectivo')
        ->call('agregarDiaNoLectivo')
        ->assertHasNoErrors();

    $justificacion = AsistenciaJustificacion::withoutGlobalScopes()
        ->where('estudiante_id', $estudianteUno->id)
        ->first();

    expect($justificacion->dias_habiles)->toBe(4);

    // Agregar un rango de vacaciones (Lun 2026-06-22 a Dom 2026-06-28 -> 5 días hábiles, excluye fin de semana)
    $component->set('rangoNoLectivo', ['start' => '2026-06-22', 'end' => '2026-06-28'])
        ->set('nuevaDescripcionNoLectiva', 'Vacaciones de invierno')
        ->call('agregarDiaNoLectivo')
        ->assertHasNoErrors();

    expect(DiaNoLectivo::withoutGlobalScopes()->where('descripcion', 'Vacaciones de invierno')->count())->toBe(5);
});

test('artisan command asistencia:importar imports csv from cli', function () {
    [, $schoolId, $academicYearId, , $estudianteUno] = setupAsistenciaEnvironment('inspector');

    $csv = implode("\n", [
        'ID,nrolista,run,Curso,alumno,telefono,comuna,mes1,mes2,mes3,mes4,mes5,mes6,mes7,mes8,mes9,mes10,mes11,mes12,total,trabajados,inasistencia,asistencia',
        '27445,5,27223229-6,1 BASICO A (110),Bobes Castro Simon,,Antofagasta,0,0,2,1,1,2,4,3,7,5,1,0,26,162,16%,84%',
    ]);

    $tmpPath = tempnam(sys_get_temp_dir(), 'fc_cli_');
    file_put_contents($tmpPath, $csv);

    try {
        $this->artisan('asistencia:importar', [
            'archivo' => $tmpPath,
            '--school' => $schoolId,
            '--year' => $academicYearId,
        ])->assertSuccessful();
    } finally {
        @unlink($tmpPath);
    }

    expect(AsistenciaRegistro::withoutGlobalScopes()->where('estudiante_id', $estudianteUno->id)->count())->toBe(1);
});

test('inspector can upload native xlsx file from fullcollege and see last update timestamp', function () {
    [$user, $schoolId, $academicYearId, , $estudianteUno, $estudianteDos] = setupAsistenciaEnvironment('inspector');

    $this->actingAs($user);

    // Crear un archivo .xlsx real mínimo (con sharedStrings, celda vacía en total y porcentaje decimal)
    $tmpXlsx = tempnam(sys_get_temp_dir(), 'fc_xlsx_').'.xlsx';
    $zip = new ZipArchive;
    $zip->open($tmpXlsx, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
        <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
            <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
            <Default Extension="xml" ContentType="application/xml"/>
            <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
            <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
            <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
        </Types>');

    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
        <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
            <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
        </Relationships>');

    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
        <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
            <sheets><sheet name="Hoja1" sheetId="1" r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/></sheets>
        </workbook>');

    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?>
        <sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="10" uniqueCount="10">
            <si><t>ID</t></si>
            <si><t>run</t></si>
            <si><t>Curso</t></si>
            <si><t>alumno</t></si>
            <si><t>total</t></si>
            <si><t>trabajados</t></si>
            <si><t>asistencia</t></si>
            <si><t>27223229-6</t></si>
            <si><t>28234386-k</t></si>
            <si><t>1 BASICO A (110)</t></si>
        </sst>');

    // Fila 1: encabezados (A..G)
    // Fila 2: estudianteUno (total=26, trabajados=162, asistencia=0.84)
    // Fila 3: estudianteDos (celda E3 vacía/omitida -> 0 faltas, trabajados=162, asistencia=1)
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
        <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
            <sheetData>
                <row r="1">
                    <c r="A1" t="s"><v>0</v></c>
                    <c r="B1" t="s"><v>1</v></c>
                    <c r="C1" t="s"><v>2</v></c>
                    <c r="D1" t="s"><v>3</v></c>
                    <c r="E1" t="s"><v>4</v></c>
                    <c r="F1" t="s"><v>5</v></c>
                    <c r="G1" t="s"><v>6</v></c>
                </row>
                <row r="2">
                    <c r="A2"><v>27445</v></c>
                    <c r="B2" t="s"><v>7</v></c>
                    <c r="C2" t="s"><v>9</v></c>
                    <c r="D2" t="inlineStr"><is><t>Bobes Castro Simon</t></is></c>
                    <c r="E2"><v>26</v></c>
                    <c r="F2"><v>162</v></c>
                    <c r="G2"><v>0.84</v></c>
                </row>
                <row r="3">
                    <c r="A3"><v>27194</v></c>
                    <c r="B3" t="s"><v>8</v></c>
                    <c r="C3" t="s"><v>9</v></c>
                    <c r="D3" t="inlineStr"><is><t>Acosta Morales Yudith</t></is></c>
                    <c r="F3"><v>162</v></c>
                    <c r="G3"><v>1</v></c>
                </row>
            </sheetData>
        </worksheet>');

    $zip->close();

    try {
        $xlsxContent = file_get_contents($tmpXlsx);
        $uploaded = UploadedFile::fake()->createWithContent('BASICA.xlsx', $xlsxContent);

        $component = Livewire::test('pages::asistencia.index')
            ->call('abrirModalImportar')
            ->set('archivosImportacion', [$uploaded])
            ->call('procesarImportacion')
            ->assertHasNoErrors()
            ->assertSee('Última actualización:');

        $regUno = AsistenciaRegistro::withoutGlobalScopes()->where('estudiante_id', $estudianteUno->id)->first();
        $regDos = AsistenciaRegistro::withoutGlobalScopes()->where('estudiante_id', $estudianteDos->id)->first();

        expect($regUno->inasistencias_reales)->toBe(26)
            ->and($regUno->porcentaje_fc)->toBe(84.0)
            ->and($regDos->inasistencias_reales)->toBe(0)
            ->and($regDos->porcentaje_fc)->toBe(100.0)
            ->and($regUno->ultima_importacion_at)->not->toBeNull();
    } finally {
        @unlink($tmpXlsx);
    }
});

test('can filter attendance by month and split cross-month justifications accurately', function () {
    [$user, $schoolId, $academicYearId, , $estudianteUno] = setupAsistenciaEnvironment('inspector');

    $this->actingAs($user);

    // Septiembre 2026: 7 inasistencias (mes_9 = 7), Octubre: 5 (mes_10 = 5)
    AsistenciaRegistro::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'estudiante_id' => $estudianteUno->id,
        'trabajados' => 162,
        'inasistencias_reales' => 12,
        'mes_9' => 7,
        'mes_10' => 5,
        'ultima_importacion_at' => now(),
    ]);

    // Justificación que cruza Agosto y Septiembre: Lun 2026-08-31 al Mié 2026-09-02
    // -> 1 día hábil en agosto, 2 días hábiles en septiembre (total 3)
    AsistenciaJustificacion::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'estudiante_id' => $estudianteUno->id,
        'user_id' => $user->id,
        'fecha_inicio' => '2026-08-31',
        'fecha_fin' => '2026-09-02',
        'dias_habiles' => 3,
        'motivo' => 'Licencia médica',
    ]);

    $component = Livewire::test('pages::asistencia.index')
        ->set('cursoSeleccionado', 'todos')
        ->set('mesSeleccionado', '9')
        ->assertSee('Inasistencia Real')
        ->assertSee('Inasistencia Final');

    $filas = $component->get('filasFiltradas');

    // Septiembre 2026 tiene 22 días hábiles (sin feriados cargados)
    // Inasistencia real mes 9 = 7, justificados en sep = 2, final = 5
    // Porcentaje = round((22 - 5) / 22 * 100, 1) = 77.3% (critica en septiembre)
    // Pero a nivel anual tiene 12 - 3 = 9 faltas de 162 = 94.4% -> normal en tarjetas KPI anuales
    expect($filas)->toHaveCount(1)
        ->and($filas[0]['inasistencias_reales'])->toBe(7)
        ->and($filas[0]['dias_justificados'])->toBe(2)
        ->and($filas[0]['inasistencia_final'])->toBe(5)
        ->and($filas[0]['trabajados'])->toBe(22)
        ->and($filas[0]['porcentaje'])->toBe(77.3)
        ->and($filas[0]['nivel_alerta'])->toBe('critica');

    $resumenAnual = $component->get('resumenAlertas');
    expect($resumenAnual['total'])->toBe(1)
        ->and($resumenAnual['normal'])->toBe(1)
        ->and($resumenAnual['critica'])->toBe(0);
});

test('table can be sorted by nro_lista, nombre and porcentaje ascending and descending', function () {
    [$user, $schoolId, $academicYearId, , $estudianteUno, $estudianteDos] = setupAsistenciaEnvironment('inspector');

    $this->actingAs($user);

    // estudianteUno = BOBES CASTRO SIMON (nro_lista=10, 84.0%)
    // estudianteDos = ACOSTA MORALES YUDITH (nro_lista=2, 100.0%)
    AsistenciaRegistro::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'estudiante_id' => $estudianteUno->id,
        'nro_lista' => 10,
        'trabajados' => 162,
        'inasistencias_reales' => 26,
        'ultima_importacion_at' => now(),
    ]);

    AsistenciaRegistro::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'estudiante_id' => $estudianteDos->id,
        'nro_lista' => 2,
        'trabajados' => 162,
        'inasistencias_reales' => 0,
        'ultima_importacion_at' => now(),
    ]);

    $component = Livewire::test('pages::asistencia.index')
        ->set('cursoSeleccionado', 'todos')
        ->set('mesSeleccionado', '');

    // Por defecto: nro_lista asc -> [2, 10]
    expect($component->get('filasFiltradas')->pluck('nro_lista')->all())->toBe([2, 10]);

    // Click nro_lista -> desc -> [10, 2]
    $component->call('sort', 'nro_lista');
    expect($component->get('filasFiltradas')->pluck('nro_lista')->all())->toBe([10, 2]);

    // Click porcentaje -> asc -> [84.0, 100.0]
    $component->call('sort', 'porcentaje');
    expect($component->get('filasFiltradas')->pluck('porcentaje')->all())->toBe([84.0, 100.0]);

    // Click porcentaje otra vez -> desc -> [100.0, 84.0]
    $component->call('sort', 'porcentaje');
    expect($component->get('filasFiltradas')->pluck('porcentaje')->all())->toBe([100.0, 84.0]);

    // Click nombre -> asc -> [ACOSTA..., BOBES...]
    $component->call('sort', 'nombre');
    expect($component->get('filasFiltradas')->pluck('estudiante_id')->all())->toBe([$estudianteDos->id, $estudianteUno->id]);

    // Click nombre otra vez -> desc -> [BOBES..., ACOSTA...]
    $component->call('sort', 'nombre');
    expect($component->get('filasFiltradas')->pluck('estudiante_id')->all())->toBe([$estudianteUno->id, $estudianteDos->id]);
});

test('inspector can open printable course attendance report and unauthorized user receives 403', function () {
    [$inspector, $schoolId, $academicYearId, $cursoId, $estudianteUno] = setupAsistenciaEnvironment('inspector');

    AsistenciaRegistro::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'estudiante_id' => $estudianteUno->id,
        'nro_lista' => 5,
        'trabajados' => 162,
        'inasistencias_reales' => 26,
        'porcentaje_fc' => 84.0,
        'ultima_importacion_at' => now(),
    ]);

    AsistenciaJustificacion::withoutGlobalScopes()->create([
        'school_id' => $schoolId,
        'academic_year_id' => $academicYearId,
        'estudiante_id' => $estudianteUno->id,
        'user_id' => $inspector->id,
        'fecha_inicio' => '2026-06-01',
        'fecha_fin' => '2026-06-05',
        'dias_habiles' => 5,
        'motivo' => 'Licencia médica',
    ]);

    $this->actingAs($inspector)
        ->get(route('asistencia.imprimir', ['curso' => $cursoId]))
        ->assertOk()
        ->assertSee('Reporte de Asistencia')
        ->assertSee('BOBES CASTRO SIMON')
        ->assertSee('84.0% real')
        ->assertSee('87.0%');

    [$docente] = setupAsistenciaEnvironment('docente');

    $this->actingAs($docente)
        ->get(route('asistencia.imprimir', ['curso' => $cursoId]))
        ->assertForbidden();
});
