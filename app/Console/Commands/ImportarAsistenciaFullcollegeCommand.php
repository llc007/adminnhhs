<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\School;
use App\Services\ImportarAsistenciaFullcollegeService;
use Illuminate\Console\Command;

class ImportarAsistenciaFullcollegeCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'asistencia:importar
        {archivo : Ruta al archivo CSV exportado desde Fullcollege.cl}
        {--school= : ID del colegio (por defecto usa el primero disponible)}
        {--year= : ID del año académico (por defecto usa el año activo del colegio)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Importa un reporte CSV de asistencia desde Fullcollege.cl para un colegio y año académico';

    /**
     * Execute the console command.
     */
    public function handle(ImportarAsistenciaFullcollegeService $service): int
    {
        $archivo = (string) $this->argument('archivo');

        if (! is_file($archivo) || ! is_readable($archivo)) {
            $this->error("No se encontró o no se puede leer el archivo: {$archivo}");

            return self::FAILURE;
        }

        $school = $this->option('school')
            ? School::find((int) $this->option('school'))
            : School::query()->orderBy('id')->first();

        if (! $school) {
            $this->error('No se encontró el colegio especificado.');

            return self::FAILURE;
        }

        $academicYear = $this->option('year')
            ? AcademicYear::withoutGlobalScopes()->where('school_id', $school->id)->find((int) $this->option('year'))
            : AcademicYear::withoutGlobalScopes()->where('school_id', $school->id)->where('is_active', true)->first();

        if (! $academicYear) {
            $this->error("No se encontró un año académico activo para el colegio {$school->name}.");

            return self::FAILURE;
        }

        $resumen = $service->importar($archivo, $school->id, $academicYear->id);

        if (! empty($resumen['errores'])) {
            foreach ($resumen['errores'] as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->info("Importación completada para {$school->name} ({$academicYear->name}):");
        $this->line("- Procesados: {$resumen['procesados']} (Creados: {$resumen['creados']}, Actualizados: {$resumen['actualizados']})");
        $this->line('- RUN no encontrados en el colegio: '.count($resumen['no_encontrados']));

        return self::SUCCESS;
    }
}
