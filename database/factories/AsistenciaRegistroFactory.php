<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\AsistenciaRegistro;
use App\Models\Estudiante;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AsistenciaRegistro>
 */
class AsistenciaRegistroFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'academic_year_id' => AcademicYear::factory(),
            'estudiante_id' => Estudiante::factory(),
            'fullcollege_id' => (string) fake()->numberBetween(20000, 30000),
            'trabajados' => 162,
            'inasistencias_reales' => fake()->numberBetween(0, 30),
            'mes_1' => 0,
            'mes_2' => 0,
            'mes_3' => 0,
            'mes_4' => 0,
            'mes_5' => 0,
            'mes_6' => 0,
            'mes_7' => 0,
            'mes_8' => 0,
            'mes_9' => 0,
            'mes_10' => 0,
            'mes_11' => 0,
            'mes_12' => 0,
            'porcentaje_fc' => 95.0,
            'ultima_importacion_at' => now(),
        ];
    }
}
