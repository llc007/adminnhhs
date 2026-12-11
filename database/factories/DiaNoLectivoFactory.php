<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\DiaNoLectivo;
use App\Models\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiaNoLectivo>
 */
class DiaNoLectivoFactory extends Factory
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
            'fecha' => fake()->dateTimeBetween('2026-03-01', '2026-12-15')->format('Y-m-d'),
            'descripcion' => fake()->sentence(3),
        ];
    }
}
