<?php

namespace App\Models;

use App\Models\Traits\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class KanbanBoard extends Model
{
    use BelongsToSchool, HasFactory, SoftDeletes;

    /**
     * Áreas sugeridas para clasificar los tableros.
     *
     * @var array<int, string>
     */
    public const AREAS = [
        'TI',
        'Dirección',
        'UTP',
        'Inspectoría',
        'Convivencia Escolar',
        'RRHH',
        'Adquisiciones',
        'Administración',
        'General',
    ];

    /**
     * Paleta sobria de acentos permitidos para tableros y columnas.
     *
     * @var array<string, string>
     */
    public const COLORES = [
        'zinc' => 'Neutro',
        'sky' => 'Azul',
        'indigo' => 'Índigo',
        'emerald' => 'Esmeralda',
        'amber' => 'Ámbar',
        'rose' => 'Rosa',
        'violet' => 'Violeta',
    ];

    protected $fillable = [
        'school_id',
        'nombre',
        'slug',
        'descripcion',
        'area',
        'color',
        'rol_acceso',
        'creado_por',
        'archivado_at',
    ];

    protected function casts(): array
    {
        return [
            'archivado_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (KanbanBoard $board): void {
            if (empty($board->slug)) {
                $base = Str::slug($board->nombre) ?: 'tablero';
                $slug = $base;
                $counter = 2;

                while (self::withTrashed()
                    ->where('school_id', $board->school_id)
                    ->where('slug', $slug)
                    ->exists()) {
                    $slug = $base.'-'.$counter;
                    $counter++;
                }

                $board->slug = $slug;
            }
        });
    }

    public function columns(): HasMany
    {
        return $this->hasMany(KanbanColumn::class, 'kanban_board_id')->orderBy('position');
    }

    public function cards(): HasMany
    {
        return $this->hasMany(KanbanCard::class, 'kanban_board_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'kanban_board_user', 'kanban_board_id', 'user_id')
            ->withPivot('rol')
            ->withTimestamps();
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    /**
     * Crea las 4 columnas estándar al inicializar un tablero nuevo.
     */
    public function crearColumnasPorDefecto(): void
    {
        $defaults = [
            ['nombre' => 'Backlog', 'color' => 'zinc', 'position' => 0, 'is_done' => false],
            ['nombre' => 'Pendientes', 'color' => 'sky', 'position' => 1, 'is_done' => false],
            ['nombre' => 'En curso', 'color' => 'amber', 'position' => 2, 'is_done' => false],
            ['nombre' => 'Finalizadas', 'color' => 'emerald', 'position' => 3, 'is_done' => true],
        ];

        foreach ($defaults as $column) {
            $this->columns()->create($column);
        }
    }

    /**
     * Filtra los tableros visibles para un usuario según rol, área o membresía.
     */
    public function scopeAccesiblePara(Builder $query, User $user): Builder
    {
        if ($user->hasRole(['superadmin', 'administrador'])) {
            return $query;
        }

        $roleNames = $user->getRoleNames()->all();

        return $query->where(function (Builder $q) use ($user, $roleNames): void {
            $q->where('creado_por', $user->id)
                ->orWhereHas('members', fn (Builder $m) => $m->where('users.id', $user->id));

            if (! empty($roleNames)) {
                $q->orWhereIn('rol_acceso', $roleNames);
            }
        });
    }

    public function esAccesiblePara(User $user): bool
    {
        if ($user->hasRole(['superadmin', 'administrador'])) {
            return true;
        }

        if ($this->creado_por === $user->id) {
            return true;
        }

        if ($this->rol_acceso && $user->hasRole($this->rol_acceso)) {
            return true;
        }

        return $this->members()->where('users.id', $user->id)->exists();
    }

    public function puedeAdministrar(User $user): bool
    {
        if ($user->hasRole(['superadmin', 'administrador'])) {
            return true;
        }

        if ($this->creado_por === $user->id) {
            return true;
        }

        return $this->members()
            ->where('users.id', $user->id)
            ->wherePivot('rol', 'admin')
            ->exists();
    }
}
