<?php

namespace App\Models;

use App\Models\Traits\BelongsToSchool;
use Database\Factories\DiaNoLectivoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'school_id',
    'academic_year_id',
    'fecha',
    'descripcion',
])]
class DiaNoLectivo extends Model
{
    use BelongsToSchool;

    /** @use HasFactory<DiaNoLectivoFactory> */
    use HasFactory;

    protected $table = 'dias_no_lectivos';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha' => 'date',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }
}
