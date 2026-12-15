<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class KanbanCard extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Paleta suave de colores para tarjetas (optimizada para alto contraste con texto).
     *
     * @var array<string, string>
     */
    public const COLORES = [
        'default' => 'Neutro',
        'sky' => 'Azul',
        'indigo' => 'Índigo',
        'emerald' => 'Esmeralda',
        'teal' => 'Turquesa',
        'amber' => 'Ámbar',
        'rose' => 'Rosa',
        'violet' => 'Violeta',
    ];

    protected $fillable = [
        'kanban_board_id',
        'kanban_column_id',
        'titulo',
        'descripcion',
        'prioridad',
        'color',
        'fecha_limite',
        'asignado_a',
        'creado_por',
        'position',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'fecha_limite' => 'date',
            'completed_at' => 'datetime',
            'position' => 'integer',
        ];
    }

    public function board(): BelongsTo
    {
        return $this->belongsTo(KanbanBoard::class, 'kanban_board_id');
    }

    public function column(): BelongsTo
    {
        return $this->belongsTo(KanbanColumn::class, 'kanban_column_id');
    }

    public function asignado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_a');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(KanbanCardLog::class, 'kanban_card_id')->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Registra una entrada en la bitácora/logs de la tarjeta.
     */
    public function registrarLog(string $contenido, string $tipo = 'comentario', ?int $userId = null): KanbanCardLog
    {
        return $this->logs()->create([
            'user_id' => $userId ?? auth()->id(),
            'tipo' => $tipo,
            'contenido' => $contenido,
        ]);
    }

    public function getEsVencidaAttribute(): bool
    {
        if ($this->completed_at !== null || ! $this->fecha_limite) {
            return false;
        }

        return $this->fecha_limite->isPast() && ! $this->fecha_limite->isToday();
    }

    public function getVenceProntoAttribute(): bool
    {
        if ($this->completed_at !== null || ! $this->fecha_limite || $this->es_vencida) {
            return false;
        }

        return $this->fecha_limite->isToday() || $this->fecha_limite->diffInDays(now()->startOfDay(), false) >= -2;
    }
}
