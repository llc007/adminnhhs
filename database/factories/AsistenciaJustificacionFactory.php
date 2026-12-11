<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\AsistenciaJustificacion;
use App\Models\Estudiante;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AsistenciaJustificacion>
 */
class AsistenciaJustificacionFactory extends Factory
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
            'user_id' => User::factory(),
            'fecha_inicio' => '2026-05-04',
            'fecha_fin' => '2026-05-06',
            'dias_habiles' => 3,
            'motivo' => 'Licencia médica',
            'observaciones' => null,
        ];
    }
}
