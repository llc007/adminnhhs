<?php

namespace App\Services;

use App\Models\AsistenciaRegistro;
use App\Models\Estudiante;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use SimpleXMLElement;
use ZipArchive;

class ImportarAsistenciaFullcollegeService
{
    /**
     * Importa uno o varios archivos Excel (.xlsx) o CSV exportados desde Fullcollege.cl.
     *
     * @param  array<int, string>|string  $filePaths
     * @return array{
     *     procesados: int,
     *     creados: int,
     *     actualizados: int,
     *     no_encontrados: array<int, array{run: string, alumno: string, curso: string}>,
     *     errores: array<int, string>
     * }
     */
    public function importar(array|string $filePaths, int $schoolId, int $academicYearId): array
    {
        $paths = is_array($filePaths) ? $filePaths : [$filePaths];

        $resumen = [
            'procesados' => 0,
            'creados' => 0,
            'actualizados' => 0,
            'no_encontrados' => [],
            'errores' => [],
        ];

        $estudiantesPorRut = $this->cargarMapaEstudiantes($schoolId);
        $ahora = now();

        DB::transaction(function () use ($paths, $schoolId, $academicYearId, $estudiantesPorRut, $ahora, &$resumen): void {
            foreach ($paths as $path) {
                if (! is_file($path) || ! is_readable($path)) {
                    $resumen['errores'][] = "No se pudo leer el archivo: {$path}";

                    continue;
                }

                $this->procesarArchivo($path, $schoolId, $academicYearId, $estudiantesPorRut, $ahora, $resumen);
            }
        });

        return $resumen;
    }

    /**
     * Normaliza un RUN/RUT chileno a formato "numero-DV" (sin puntos, DV en mayúscula).
     *
     * @return array{rut_numero: string, rut_dv: string, clave: string}|null
     */
    public function normalizarRut(?string $rut): ?array
    {
        if ($rut === null) {
            return null;
        }

        $limpio = preg_replace('/[.\s]/', '', trim($rut));
        if ($limpio === null || $limpio === '') {
            return null;
        }

        if (str_contains($limpio, '-')) {
            [$numero, $dv] = explode('-', $limpio, 2);
        } else {
            if (strlen($limpio) < 2) {
                return null;
            }

            $numero = substr($limpio, 0, -1);
            $dv = substr($limpio, -1);
        }

        $rutNumero = ltrim((string) preg_replace('/\D/', '', $numero), '0');
        $rutDv = strtoupper(trim($dv));

        if ($rutNumero === '' || $rutDv === '') {
            return null;
        }

        return [
            'rut_numero' => $rutNumero,
            'rut_dv' => $rutDv,
            'clave' => "{$rutNumero}-{$rutDv}",
        ];
    }

    /**
     * @return array<string, int>
     */
    private function cargarMapaEstudiantes(int $schoolId): array
    {
        $mapa = [];

        $estudiantes = Estudiante::where('school_id', $schoolId)
            ->whereNotNull('rut_numero')
            ->get(['id', 'rut_numero', 'rut_dv']);

        foreach ($estudiantes as $estudiante) {
            $numero = ltrim((string) preg_replace('/\D/', '', (string) $estudiante->rut_numero), '0');
            $dv = strtoupper(trim((string) $estudiante->rut_dv));

            if ($numero !== '' && $dv !== '') {
                $mapa["{$numero}-{$dv}"] = $estudiante->id;
            }
        }

        return $mapa;
    }

    /**
     * @param  array<string, int>  $estudiantesPorRut
     * @param  array{
     *     procesados: int,
     *     creados: int,
     *     actualizados: int,
     *     no_encontrados: array<int, array{run: string, alumno: string, curso: string}>,
     *     errores: array<int, string>
     * }  $resumen
     */
    private function procesarArchivo(
        string $path,
        int $schoolId,
        int $academicYearId,
        array $estudiantesPorRut,
        CarbonInterface $ahora,
        array &$resumen
    ): void {
        $esXlsx = $this->esArchivoXlsx($path);

        $filas = $esXlsx
            ? $this->leerFilasXlsx($path, $resumen['errores'])
            : $this->leerFilasCsv($path, $resumen['errores']);

        if (count($filas) < 2) {
            if (empty($resumen['errores'])) {
                $resumen['errores'][] = 'El archivo no contiene filas de datos.';
            }

            return;
        }

        // Buscar la fila de encabezados (por si el Excel de Fullcollege trae filas de título arriba)
        $indiceEncabezado = null;
        $indices = [];

        foreach ($filas as $idxFila => $filaCandidata) {
            $mapaCandidato = [];
            foreach ($filaCandidata as $idxCol => $col) {
                $clave = strtolower(trim((string) $col));
                if ($clave !== '') {
                    $mapaCandidato[$clave] = $idxCol;
                }
            }

            if (isset($mapaCandidato['run']) && isset($mapaCandidato['trabajados'])) {
                $indiceEncabezado = $idxFila;
                $indices = $mapaCandidato;
                break;
            }
        }

        if ($indiceEncabezado === null) {
            $resumen['errores'][] = 'El archivo no tiene las columnas esperadas de Fullcollege (run, trabajados, total).';

            return;
        }

        $totalFilas = count($filas);
        for ($i = $indiceEncabezado + 1; $i < $totalFilas; $i++) {
            $fila = $filas[$i];

            $runCrudo = trim((string) ($fila[$indices['run']] ?? ''));
            if ($runCrudo === '') {
                continue;
            }

            $rutNormalizado = $this->normalizarRut($runCrudo);
            $alumnoNombre = isset($indices['alumno']) ? trim((string) ($fila[$indices['alumno']] ?? '')) : '';
            $cursoNombre = isset($indices['curso']) ? trim((string) ($fila[$indices['curso']] ?? '')) : '';

            if ($rutNormalizado === null || ! isset($estudiantesPorRut[$rutNormalizado['clave']])) {
                $resumen['no_encontrados'][] = [
                    'run' => $runCrudo,
                    'alumno' => $alumnoNombre,
                    'curso' => $cursoNombre,
                ];

                continue;
            }

            $estudianteId = $estudiantesPorRut[$rutNormalizado['clave']];
            $trabajados = $this->parsearEntero($fila[$indices['trabajados']] ?? '0');

            // Extraer inasistencias mensuales (mes1..mes12)
            $meses = [];
            $sumaMeses = 0;
            for ($m = 1; $m <= 12; $m++) {
                $colKey = "mes{$m}";
                $valorMes = isset($indices[$colKey]) ? $this->parsearEntero($fila[$indices[$colKey]] ?? '0') : 0;
                $meses["mes_{$m}"] = min(255, max(0, $valorMes));
                $sumaMeses += $valorMes;
            }

            // En Fullcollege, 'total' viene vacío cuando el estudiante tiene 0 inasistencias.
            $totalCrudo = isset($indices['total']) ? trim((string) ($fila[$indices['total']] ?? '')) : '';
            $inasistenciasReales = $totalCrudo === '' ? $sumaMeses : $this->parsearEntero($totalCrudo);

            $porcentajeFc = null;
            if (isset($indices['asistencia'])) {
                $porcentajeFc = $this->parsearPorcentaje($fila[$indices['asistencia']] ?? null, $esXlsx);
            }

            $fullcollegeId = isset($indices['id']) ? trim((string) ($fila[$indices['id']] ?? '')) : null;
            $nroListaCrudo = isset($indices['nrolista']) ? trim((string) ($fila[$indices['nrolista']] ?? '')) : '';
            $nroLista = $nroListaCrudo !== '' ? $this->parsearEntero($nroListaCrudo) : null;

            $registro = AsistenciaRegistro::withoutGlobalScopes()->updateOrCreate(
                [
                    'school_id' => $schoolId,
                    'academic_year_id' => $academicYearId,
                    'estudiante_id' => $estudianteId,
                ],
                array_merge($meses, [
                    'fullcollege_id' => $fullcollegeId !== '' ? $fullcollegeId : null,
                    'nro_lista' => $nroLista,
                    'trabajados' => max(0, $trabajados),
                    'inasistencias_reales' => max(0, $inasistenciasReales),
                    'porcentaje_fc' => $porcentajeFc,
                    'ultima_importacion_at' => $ahora,
                ])
            );

            $resumen['procesados']++;
            if ($registro->wasRecentlyCreated) {
                $resumen['creados']++;
            } else {
                $resumen['actualizados']++;
            }
        }
    }

    private function esArchivoXlsx(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $bytes = fread($handle, 4);
        fclose($handle);

        return $bytes === "PK\x03\x04";
    }

    /**
     * Lee las filas de un archivo .xlsx nativamente usando ZipArchive + SimpleXML.
     *
     * @param  array<int, string>  $errores
     * @return array<int, array<int, string>>
     */
    private function leerFilasXlsx(string $path, array &$errores): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            $errores[] = 'No se pudo abrir el archivo Excel (.xlsx). Verifica que no esté corrupto.';

            return [];
        }

        try {
            $sharedStrings = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $sst = @simplexml_load_string($sharedXml);
                if ($sst instanceof SimpleXMLElement) {
                    foreach ($sst->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string) $si->t;
                        } else {
                            $texto = '';
                            foreach ($si->r as $run) {
                                $texto .= (string) $run->t;
                            }
                            $sharedStrings[] = $texto;
                        }
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                // Buscar cualquier hoja si no se llama sheet1.xml
                for ($idx = 0; $idx < $zip->numFiles; $idx++) {
                    $nombre = (string) $zip->getNameIndex($idx);
                    if (str_starts_with($nombre, 'xl/worksheets/sheet') && str_ends_with($nombre, '.xml')) {
                        $sheetXml = $zip->getFromName($nombre);
                        break;
                    }
                }
            }

            if ($sheetXml === false) {
                $errores[] = 'El archivo Excel (.xlsx) no contiene ninguna hoja de cálculo válida.';

                return [];
            }

            $sheet = @simplexml_load_string($sheetXml);
            if (! $sheet instanceof SimpleXMLElement || ! isset($sheet->sheetData)) {
                $errores[] = 'No se pudo interpretar el contenido del archivo Excel (.xlsx).';

                return [];
            }

            $filas = [];
            foreach ($sheet->sheetData->row as $row) {
                $fila = [];
                $colFallback = 0;

                foreach ($row->c as $cell) {
                    $ref = (string) $cell['r'];
                    $colIndex = $ref !== '' ? $this->columnaAIndice($ref) : $colFallback;
                    $colFallback = $colIndex + 1;

                    $tipo = (string) $cell['t'];
                    $valor = '';

                    if ($tipo === 's') {
                        $idxString = (int) $cell->v;
                        $valor = $sharedStrings[$idxString] ?? '';
                    } elseif ($tipo === 'inlineStr') {
                        $valor = isset($cell->is->t) ? (string) $cell->is->t : '';
                    } else {
                        $valor = isset($cell->v) ? (string) $cell->v : '';
                    }

                    $fila[$colIndex] = $valor;
                }

                if (! empty($fila)) {
                    $filas[] = $fila;
                }
            }

            return $filas;
        } finally {
            $zip->close();
        }
    }

    /**
     * Convierte una referencia de celda Excel (ej. "A1", "T2", "AA5") a índice 0-based.
     */
    private function columnaAIndice(string $referencia): int
    {
        $letras = preg_replace('/[^A-Z]/', '', strtoupper($referencia)) ?? '';
        $indice = 0;
        $len = strlen($letras);

        for ($i = 0; $i < $len; $i++) {
            $indice = ($indice * 26) + (ord($letras[$i]) - ord('A') + 1);
        }

        return max(0, $indice - 1);
    }

    /**
     * @param  array<int, string>  $errores
     * @return array<int, array<int, string>>
     */
    private function leerFilasCsv(string $path, array &$errores): array
    {
        $contenido = file_get_contents($path);
        if ($contenido === false || trim($contenido) === '') {
            $errores[] = 'El archivo está vacío o no pudo leerse.';

            return [];
        }

        if (str_starts_with($contenido, "\xEF\xBB\xBF")) {
            $contenido = substr($contenido, 3);
        } elseif (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }

        $contenido = str_replace(["\r\n", "\r"], "\n", $contenido);
        $lineas = array_values(array_filter(explode("\n", $contenido), fn (string $linea): bool => trim($linea) !== ''));

        if (empty($lineas)) {
            return [];
        }

        $primeraLinea = $lineas[0];
        $separador = substr_count($primeraLinea, ';') > substr_count($primeraLinea, ',') ? ';' : ',';

        $filas = [];
        foreach ($lineas as $linea) {
            $filas[] = array_map(fn (?string $v): string => (string) $v, str_getcsv($linea, $separador));
        }

        return $filas;
    }

    private function parsearPorcentaje(?string $valor, bool $esXlsx): ?float
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim($valor);
        if ($texto === '') {
            return null;
        }

        $tieneSignoPorcentaje = str_contains($texto, '%');
        $limpio = str_replace(['%', ' ', ','], ['', '', '.'], $texto);

        if ($limpio === '' || ! is_numeric($limpio)) {
            return null;
        }

        $numero = (float) $limpio;

        // En archivos .xlsx nativos, Excel almacena porcentajes como decimal entre 0 y 1 (ej. 0.84 = 84%)
        if ($esXlsx && ! $tieneSignoPorcentaje && $numero >= 0.0 && $numero <= 1.0) {
            return round($numero * 100, 2);
        }

        return round($numero, 2);
    }

    private function parsearEntero(?string $valor): int
    {
        if ($valor === null) {
            return 0;
        }

        $texto = trim($valor);
        if ($texto === '') {
            return 0;
        }

        if (is_numeric($texto)) {
            return (int) round((float) $texto);
        }

        $limpio = preg_replace('/[^\d]/', '', $texto);

        return $limpio === null || $limpio === '' ? 0 : (int) $limpio;
    }
}
