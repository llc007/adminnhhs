<?php

use App\Models\KanbanBoard;
use App\Models\KanbanCard;
use App\Models\KanbanCardLog;
use App\Models\KanbanColumn;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    public KanbanBoard $board;

    // Filtros del tablero
    #[Url]
    public string $search = '';

    #[Url]
    public string $filtroPrioridad = 'todas';

    #[Url]
    public string $filtroAsignado = 'todos';

    public bool $soloVencidas = false;

    // Quick-add tarjeta inline por columna
    public ?int $addingCardColumnId = null;

    public string $quickCardTitle = '';

    // Quick-add columna inline
    public bool $showAddColumn = false;

    public string $newColumnName = '';

    public string $newColumnColor = 'zinc';

    public bool $newColumnIsDone = false;

    // Modal Editar Columna
    public bool $showModalEditColumn = false;

    public ?int $editingColumnId = null;

    public string $editColumnName = '';

    public string $editColumnColor = 'zinc';

    public bool $editColumnIsDone = false;

    // Modal Confirmar Eliminar Columna
    public bool $showModalDeleteColumn = false;

    public ?int $deletingColumnId = null;

    public string $deletingColumnName = '';

    public int $deletingColumnCardsCount = 0;

    // Modal Crear Tarjeta completa
    public bool $showModalCreateCard = false;

    public ?int $createColumnId = null;

    public string $createTitulo = '';

    public string $createDescripcion = '';

    public string $createPrioridad = 'media';

    public string $createColor = 'default';

    public ?string $createFechaLimite = null;

    public ?int $createAsignadoA = null;

    // Modal Detalle de Tarjeta + Logs
    public bool $showModalCard = false;

    public ?int $activeCardId = null;

    public string $cardTitulo = '';

    public string $cardDescripcion = '';

    public int $cardColumnId = 0;

    public string $cardPrioridad = 'media';

    public string $cardColor = 'default';

    public ?string $cardFechaLimite = null;

    public ?int $cardAsignadoA = null;

    public string $nuevoLog = '';

    // Modal Confirmar Eliminar Tarjeta
    public bool $showModalDeleteCard = false;

    public function mount(KanbanBoard $board): void
    {
        $this->authorize('view', $board);
        $this->board = $board;

        if ($this->board->columns()->count() === 0) {
            $this->board->crearColumnasPorDefecto();
        }
    }

    public function rendering($view): void
    {
        $view->title($this->board->nombre.' — Tableros');
    }

    #[Computed]
    public function columns(): Collection
    {
        return $this->board->columns()
            ->with([
                'cards' => function ($q): void {
                    $q->with(['asignado', 'creador'])
                        ->withCount('logs')
                        ->when(trim($this->search) !== '', function ($sub): void {
                            $term = trim($this->search);
                            $sub->where(function ($w) use ($term): void {
                                $w->where('titulo', 'like', "%{$term}%")
                                    ->orWhere('descripcion', 'like', "%{$term}%");
                            });
                        })
                        ->when($this->filtroPrioridad !== 'todas', fn ($sub) => $sub->where('prioridad', $this->filtroPrioridad))
                        ->when($this->filtroAsignado !== 'todos', function ($sub): void {
                            if ($this->filtroAsignado === 'sin_asignar') {
                                $sub->whereNull('asignado_a');
                            } else {
                                $sub->where('asignado_a', (int) $this->filtroAsignado);
                            }
                        })
                        ->when($this->soloVencidas, function ($sub): void {
                            $sub->whereNull('completed_at')
                                ->whereNotNull('fecha_limite')
                                ->whereDate('fecha_limite', '<', now('America/Santiago')->toDateString());
                        })
                        ->orderBy('position')
                        ->orderBy('id');
                },
            ])
            ->get();
    }

    #[Computed]
    public function activeCard(): ?KanbanCard
    {
        if (! $this->activeCardId) {
            return null;
        }

        return KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->with(['column', 'asignado', 'creador', 'logs.user'])
            ->find($this->activeCardId);
    }

    #[Computed]
    public function usuariosAsignables(): Collection
    {
        $schoolId = $this->board->school_id;

        return User::query()
            ->when($schoolId, function ($q) use ($schoolId): void {
                $q->where(function ($sub) use ($schoolId): void {
                    $sub->where('current_school_id', $schoolId)
                        ->orWhereHas('schools', fn ($s) => $s->where('schools.id', $schoolId));
                });
            })
            ->whereDoesntHave('roles', fn ($r) => $r->where('name', 'estudiante'))
            ->orderBy('nombres')
            ->orderBy('apellido_pat')
            ->get();
    }

    #[Computed]
    public function tieneFiltrosActivos(): bool
    {
        return trim($this->search) !== ''
            || $this->filtroPrioridad !== 'todas'
            || $this->filtroAsignado !== 'todos'
            || $this->soloVencidas;
    }

    public function limpiarFiltros(): void
    {
        $this->search = '';
        $this->filtroPrioridad = 'todas';
        $this->filtroAsignado = 'todos';
        $this->soloVencidas = false;
    }

    // =========================================================================
    // DRAG & DROP (Livewire 4 wire:sort)
    // =========================================================================

    public function moverTarea(int|string $cardId, int $position, int|string $targetColumnId): void
    {
        $this->authorize('view', $this->board);

        $card = KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->with('column')
            ->findOrFail((int) $cardId);

        $targetColumn = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail((int) $targetColumnId);

        $sourceColumn = $card->column;
        $changedColumn = $card->kanban_column_id !== $targetColumn->id;

        DB::transaction(function () use ($card, $sourceColumn, $targetColumn, $position, $changedColumn): void {
            // Reordenar columna destino
            $targetCards = KanbanCard::query()
                ->where('kanban_column_id', $targetColumn->id)
                ->where('id', '!=', $card->id)
                ->orderBy('position')
                ->orderBy('id')
                ->pluck('id')
                ->all();

            $insertAt = max(0, min($position, count($targetCards)));
            array_splice($targetCards, $insertAt, 0, [$card->id]);

            $completedAt = $card->completed_at;
            if ($changedColumn) {
                if ($targetColumn->is_done) {
                    $completedAt = $completedAt ?? now();
                } else {
                    $completedAt = null;
                }
            }

            $card->update([
                'kanban_column_id' => $targetColumn->id,
                'position' => $insertAt,
                'completed_at' => $completedAt,
            ]);

            foreach ($targetCards as $idx => $id) {
                KanbanCard::where('id', $id)->update(['position' => $idx]);
            }

            // Reindexar columna origen si cambió
            if ($changedColumn && $sourceColumn) {
                $sourceIds = KanbanCard::query()
                    ->where('kanban_column_id', $sourceColumn->id)
                    ->orderBy('position')
                    ->orderBy('id')
                    ->pluck('id')
                    ->all();

                foreach ($sourceIds as $idx => $id) {
                    KanbanCard::where('id', $id)->update(['position' => $idx]);
                }

                $card->registrarLog(
                    "Movió la tarea de «{$sourceColumn->nombre}» a «{$targetColumn->nombre}».",
                    'sistema'
                );
            }
        });

        unset($this->columns);
    }

    // =========================================================================
    // CREACIÓN RÁPIDA Y COMPLETA DE TARJETAS
    // =========================================================================

    public function iniciarQuickAdd(int $columnId): void
    {
        $this->addingCardColumnId = $columnId;
        $this->quickCardTitle = '';
    }

    public function cancelarQuickAdd(): void
    {
        $this->addingCardColumnId = null;
        $this->quickCardTitle = '';
    }

    public function guardarQuickCard(): void
    {
        $this->authorize('view', $this->board);

        $titulo = trim($this->quickCardTitle);
        if ($titulo === '' || ! $this->addingCardColumnId) {
            return;
        }

        $column = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->addingCardColumnId);

        $nextPos = ((int) KanbanCard::where('kanban_column_id', $column->id)->max('position')) + 1;

        $card = KanbanCard::create([
            'kanban_board_id' => $this->board->id,
            'kanban_column_id' => $column->id,
            'titulo' => $titulo,
            'prioridad' => 'media',
            'creado_por' => auth()->id(),
            'position' => $nextPos,
            'completed_at' => $column->is_done ? now() : null,
        ]);

        $card->registrarLog("Creó la tarea en «{$column->nombre}».", 'sistema');

        $this->quickCardTitle = '';
        $this->addingCardColumnId = null;
        unset($this->columns);
    }

    public function abrirModalCrearTarjeta(?int $columnId = null): void
    {
        $this->resetValidation();
        $firstColumn = $this->board->columns()->first();
        $this->createColumnId = $columnId ?? $firstColumn?->id;
        $this->createTitulo = '';
        $this->createDescripcion = '';
        $this->createPrioridad = 'media';
        $this->createColor = 'default';
        $this->createFechaLimite = null;
        $this->createAsignadoA = auth()->id();
        $this->showModalCreateCard = true;
    }

    public function crearTarjetaCompleta(): void
    {
        $this->authorize('view', $this->board);

        $this->validate([
            'createTitulo' => 'required|string|max:255',
            'createDescripcion' => 'nullable|string|max:5000',
            'createColumnId' => 'required|integer|exists:kanban_columns,id',
            'createPrioridad' => 'required|in:baja,media,alta,urgente',
            'createColor' => 'required|in:'.implode(',', array_keys(KanbanCard::COLORES)),
            'createFechaLimite' => 'nullable|date',
            'createAsignadoA' => 'nullable|integer|exists:users,id',
        ], [
            'createTitulo.required' => 'El título de la tarea es obligatorio.',
        ]);

        $column = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->createColumnId);

        $nextPos = ((int) KanbanCard::where('kanban_column_id', $column->id)->max('position')) + 1;

        $card = KanbanCard::create([
            'kanban_board_id' => $this->board->id,
            'kanban_column_id' => $column->id,
            'titulo' => trim($this->createTitulo),
            'descripcion' => trim($this->createDescripcion) !== '' ? trim($this->createDescripcion) : null,
            'prioridad' => $this->createPrioridad,
            'color' => $this->createColor,
            'fecha_limite' => $this->createFechaLimite ?: null,
            'asignado_a' => $this->createAsignadoA ?: null,
            'creado_por' => auth()->id(),
            'position' => $nextPos,
            'completed_at' => $column->is_done ? now() : null,
        ]);

        $card->registrarLog("Creó la tarea en «{$column->nombre}».", 'sistema');

        $this->showModalCreateCard = false;
        unset($this->columns);
        Flux::toast('Tarea creada en '.$column->nombre.'.');
    }

    // =========================================================================
    // DETALLE DE TARJETA Y LOGS
    // =========================================================================

    public function abrirTarjeta(int $cardId): void
    {
        $this->resetValidation();
        $card = KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($cardId);

        $this->activeCardId = $card->id;
        $this->cardTitulo = $card->titulo;
        $this->cardDescripcion = $card->descripcion ?? '';
        $this->cardColumnId = $card->kanban_column_id;
        $this->cardPrioridad = $card->prioridad;
        $this->cardColor = $card->color ?? 'default';
        $this->cardFechaLimite = $card->fecha_limite ? $card->fecha_limite->format('Y-m-d') : null;
        $this->cardAsignadoA = $card->asignado_a;
        $this->nuevoLog = '';
        $this->showModalCard = true;
        unset($this->activeCard);
    }

    public function cambiarColorTarjeta(string $color): void
    {
        $this->authorize('view', $this->board);

        if (! $this->activeCardId || ! array_key_exists($color, KanbanCard::COLORES)) {
            return;
        }

        $card = KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->activeCardId);

        $card->update(['color' => $color]);
        $this->cardColor = $color;

        unset($this->activeCard, $this->columns);
    }

    public function guardarCambiosTarjeta(): void
    {
        $this->authorize('view', $this->board);

        if (! $this->activeCardId) {
            return;
        }

        $this->validate([
            'cardTitulo' => 'required|string|max:255',
            'cardDescripcion' => 'nullable|string|max:5000',
            'cardColumnId' => 'required|integer|exists:kanban_columns,id',
            'cardPrioridad' => 'required|in:baja,media,alta,urgente',
            'cardColor' => 'required|in:'.implode(',', array_keys(KanbanCard::COLORES)),
            'cardFechaLimite' => 'nullable|date',
            'cardAsignadoA' => 'nullable|integer|exists:users,id',
        ], [
            'cardTitulo.required' => 'El título es obligatorio.',
        ]);

        $card = KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->with('column')
            ->findOrFail($this->activeCardId);

        $targetColumn = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->cardColumnId);

        $oldColumn = $card->column;
        $oldFecha = $card->fecha_limite?->format('Y-m-d');
        $newFecha = $this->cardFechaLimite ?: null;
        $oldPrioridad = $card->prioridad;
        $changedColumn = $card->kanban_column_id !== $targetColumn->id;

        $completedAt = $card->completed_at;
        if ($changedColumn) {
            $completedAt = $targetColumn->is_done ? ($completedAt ?? now()) : null;
        }

        $card->update([
            'titulo' => trim($this->cardTitulo),
            'descripcion' => trim($this->cardDescripcion) !== '' ? trim($this->cardDescripcion) : null,
            'kanban_column_id' => $targetColumn->id,
            'prioridad' => $this->cardPrioridad,
            'color' => $this->cardColor,
            'fecha_limite' => $newFecha,
            'asignado_a' => $this->cardAsignadoA ?: null,
            'completed_at' => $completedAt,
        ]);

        if ($changedColumn && $oldColumn) {
            $card->registrarLog("Movió la tarea de «{$oldColumn->nombre}» a «{$targetColumn->nombre}».", 'sistema');
        }

        if ($oldFecha !== $newFecha) {
            $textoFecha = $newFecha ? \Carbon\Carbon::parse($newFecha)->format('d/m/Y') : 'Sin fecha límite';
            $card->registrarLog("Actualizó la fecha límite a {$textoFecha}.", 'sistema');
        }

        if ($oldPrioridad !== $this->cardPrioridad) {
            $card->registrarLog('Cambió la prioridad a '.ucfirst($this->cardPrioridad).'.', 'sistema');
        }

        unset($this->activeCard, $this->columns);
        Flux::toast('Cambios guardados.');
    }

    public function agregarLog(): void
    {
        $this->authorize('view', $this->board);

        if (! $this->activeCardId) {
            return;
        }

        $this->validate([
            'nuevoLog' => 'required|string|min:1|max:4000',
        ], [
            'nuevoLog.required' => 'Escribe un mensaje para registrar en el log.',
        ]);

        $card = KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->activeCardId);

        $card->registrarLog(trim($this->nuevoLog), 'comentario');

        $this->nuevoLog = '';
        unset($this->activeCard, $this->columns);
        Flux::toast('Log registrado.');
    }

    public function eliminarLog(int $logId): void
    {
        $this->authorize('view', $this->board);

        if (! $this->activeCardId) {
            return;
        }

        $log = KanbanCardLog::query()
            ->where('kanban_card_id', $this->activeCardId)
            ->findOrFail($logId);

        if ($log->user_id !== auth()->id() && ! $this->board->puedeAdministrar(auth()->user())) {
            abort(403);
        }

        $log->delete();
        unset($this->activeCard, $this->columns);
    }

    public function solicitarEliminarTarjeta(): void
    {
        if (! $this->activeCardId) {
            return;
        }
        $this->showModalDeleteCard = true;
    }

    public function confirmarEliminarTarjeta(): void
    {
        $this->authorize('view', $this->board);

        if (! $this->activeCardId) {
            return;
        }

        $card = KanbanCard::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->activeCardId);

        $card->delete();

        $this->showModalDeleteCard = false;
        $this->showModalCard = false;
        $this->activeCardId = null;
        unset($this->activeCard, $this->columns);
        Flux::toast('Tarjeta eliminada.');
    }

    // =========================================================================
    // GESTIÓN DE COLUMNAS (Añadir, Renombrar, Reordenar, Eliminar)
    // =========================================================================

    public function crearColumna(): void
    {
        $this->authorize('view', $this->board);

        $this->validate([
            'newColumnName' => 'required|string|max:80',
            'newColumnColor' => 'required|in:'.implode(',', array_keys(KanbanBoard::COLORES)),
        ], [
            'newColumnName.required' => 'Ingresa un nombre para la columna.',
        ]);

        $nextPos = ((int) $this->board->columns()->max('position')) + 1;

        $this->board->columns()->create([
            'nombre' => trim($this->newColumnName),
            'color' => $this->newColumnColor,
            'position' => $nextPos,
            'is_done' => $this->newColumnIsDone,
        ]);

        $this->newColumnName = '';
        $this->newColumnColor = 'zinc';
        $this->newColumnIsDone = false;
        $this->showAddColumn = false;
        unset($this->columns);
        Flux::toast('Columna añadida al tablero.');
    }

    public function abrirModalEditarColumna(int $columnId): void
    {
        $this->resetValidation();
        $column = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($columnId);

        $this->editingColumnId = $column->id;
        $this->editColumnName = $column->nombre;
        $this->editColumnColor = $column->color;
        $this->editColumnIsDone = $column->is_done;
        $this->showModalEditColumn = true;
    }

    public function guardarColumna(): void
    {
        $this->authorize('view', $this->board);

        $this->validate([
            'editColumnName' => 'required|string|max:80',
            'editColumnColor' => 'required|in:'.implode(',', array_keys(KanbanBoard::COLORES)),
        ]);

        $column = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->editingColumnId);

        $column->update([
            'nombre' => trim($this->editColumnName),
            'color' => $this->editColumnColor,
            'is_done' => $this->editColumnIsDone,
        ]);

        $this->showModalEditColumn = false;
        unset($this->columns);
        Flux::toast('Columna actualizada.');
    }

    public function moverColumna(int $columnId, string $direccion): void
    {
        $this->authorize('view', $this->board);

        $cols = $this->board->columns()->get()->values();
        $index = $cols->search(fn (KanbanColumn $c) => $c->id === $columnId);

        if ($index === false) {
            return;
        }

        $swapIndex = $direccion === 'izquierda' ? $index - 1 : $index + 1;
        if (! isset($cols[$swapIndex])) {
            return;
        }

        $orderedIds = $cols->pluck('id')->all();
        [$orderedIds[$index], $orderedIds[$swapIndex]] = [$orderedIds[$swapIndex], $orderedIds[$index]];

        DB::transaction(function () use ($orderedIds): void {
            foreach ($orderedIds as $pos => $id) {
                KanbanColumn::where('id', $id)->update(['position' => $pos]);
            }
        });

        unset($this->columns);
    }

    public function solicitarEliminarColumna(int $columnId): void
    {
        if ($this->board->columns()->count() <= 1) {
            Flux::toast('El tablero debe tener al menos una columna.');

            return;
        }

        $column = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->withCount('cards')
            ->findOrFail($columnId);

        $this->deletingColumnId = $column->id;
        $this->deletingColumnName = $column->nombre;
        $this->deletingColumnCardsCount = (int) $column->cards_count;
        $this->showModalDeleteColumn = true;
    }

    public function confirmarEliminarColumna(): void
    {
        $this->authorize('view', $this->board);

        if (! $this->deletingColumnId || $this->board->columns()->count() <= 1) {
            $this->showModalDeleteColumn = false;

            return;
        }

        $column = KanbanColumn::query()
            ->where('kanban_board_id', $this->board->id)
            ->findOrFail($this->deletingColumnId);

        $fallbackColumn = $this->board->columns()
            ->where('id', '!=', $column->id)
            ->first();

        DB::transaction(function () use ($column, $fallbackColumn): void {
            if ($fallbackColumn) {
                $maxPos = (int) KanbanCard::where('kanban_column_id', $fallbackColumn->id)->max('position');
                $cards = KanbanCard::where('kanban_column_id', $column->id)->orderBy('position')->get();

                foreach ($cards as $card) {
                    $maxPos++;
                    $card->update([
                        'kanban_column_id' => $fallbackColumn->id,
                        'position' => $maxPos,
                    ]);
                    $card->registrarLog("Movida automáticamente a «{$fallbackColumn->nombre}» al eliminar la columna «{$column->nombre}».", 'sistema');
                }
            }

            $column->delete();
        });

        $this->showModalDeleteColumn = false;
        $this->deletingColumnId = null;
        unset($this->columns);
        Flux::toast('Columna eliminada.');
    }

    // =========================================================================
    // HELPERS VISUALES
    // =========================================================================

    public function colorDotClass(string $color): string
    {
        return match ($color) {
            'sky' => 'bg-sky-500',
            'indigo' => 'bg-indigo-500',
            'emerald' => 'bg-emerald-500',
            'amber' => 'bg-amber-500',
            'rose' => 'bg-rose-500',
            'violet' => 'bg-violet-500',
            default => 'bg-zinc-400 dark:bg-zinc-500',
        };
    }

    public function prioridadBadgeColor(string $prioridad): string
    {
        return match ($prioridad) {
            'urgente' => 'red',
            'alta' => 'amber',
            'media' => 'zinc',
            'baja' => 'sky',
            default => 'zinc',
        };
    }

    public function cardSurfaceClasses(?string $color): string
    {
        return match ($color) {
            'sky' => '!bg-sky-50/90 dark:!bg-sky-950/35 !ring-sky-200/90 dark:!ring-sky-800/70 hover:!ring-sky-300 dark:hover:!ring-sky-700',
            'indigo' => '!bg-indigo-50/90 dark:!bg-indigo-950/35 !ring-indigo-200/90 dark:!ring-indigo-800/70 hover:!ring-indigo-300 dark:hover:!ring-indigo-700',
            'emerald' => '!bg-emerald-50/90 dark:!bg-emerald-950/35 !ring-emerald-200/90 dark:!ring-emerald-800/70 hover:!ring-emerald-300 dark:hover:!ring-emerald-700',
            'teal' => '!bg-teal-50/90 dark:!bg-teal-950/35 !ring-teal-200/90 dark:!ring-teal-800/70 hover:!ring-teal-300 dark:hover:!ring-teal-700',
            'amber' => '!bg-amber-50/90 dark:!bg-amber-950/35 !ring-amber-200/90 dark:!ring-amber-800/70 hover:!ring-amber-300 dark:hover:!ring-amber-700',
            'rose' => '!bg-rose-50/90 dark:!bg-rose-950/35 !ring-rose-200/90 dark:!ring-rose-800/70 hover:!ring-rose-300 dark:hover:!ring-rose-700',
            'violet' => '!bg-violet-50/90 dark:!bg-violet-950/35 !ring-violet-200/90 dark:!ring-violet-800/70 hover:!ring-violet-300 dark:hover:!ring-violet-700',
            default => 'bg-white dark:bg-zinc-800/90 ring-zinc-200/90 dark:ring-zinc-700/80 hover:ring-zinc-300 dark:hover:ring-zinc-600',
        };
    }

    public function cardDividerClasses(?string $color): string
    {
        return match ($color) {
            'sky' => 'border-sky-200/70 dark:border-sky-800/60',
            'indigo' => 'border-indigo-200/70 dark:border-indigo-800/60',
            'emerald' => 'border-emerald-200/70 dark:border-emerald-800/60',
            'teal' => 'border-teal-200/70 dark:border-teal-800/60',
            'amber' => 'border-amber-200/70 dark:border-amber-800/60',
            'rose' => 'border-rose-200/70 dark:border-rose-800/60',
            'violet' => 'border-violet-200/70 dark:border-violet-800/60',
            default => 'border-zinc-100 dark:border-zinc-700/60',
        };
    }

    public function cardSwatchClasses(string $color): string
    {
        return match ($color) {
            'sky' => 'bg-sky-200 dark:bg-sky-800 border-sky-300 dark:border-sky-600',
            'indigo' => 'bg-indigo-200 dark:bg-indigo-800 border-indigo-300 dark:border-indigo-600',
            'emerald' => 'bg-emerald-200 dark:bg-emerald-800 border-emerald-300 dark:border-emerald-600',
            'teal' => 'bg-teal-200 dark:bg-teal-800 border-teal-300 dark:border-teal-600',
            'amber' => 'bg-amber-200 dark:bg-amber-800 border-amber-300 dark:border-amber-600',
            'rose' => 'bg-rose-200 dark:bg-rose-800 border-rose-300 dark:border-rose-600',
            'violet' => 'bg-violet-200 dark:bg-violet-800 border-violet-300 dark:border-violet-600',
            default => 'bg-white dark:bg-zinc-700 border-zinc-300 dark:border-zinc-500',
        };
    }
}; ?>

<div class="flex flex-col gap-5">
    <!-- Header del Tablero -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0 space-y-1">
            <div class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                <a href="{{ route('tableros.index') }}" wire:navigate class="inline-flex items-center gap-1 hover:text-zinc-900 dark:hover:text-zinc-100 transition-colors">
                    <flux:icon name="arrow-left" class="size-3.5" />
                    Tableros
                </a>
                <span>/</span>
                <span>{{ $board->area }}</span>
            </div>

            <div class="flex items-center gap-2.5">
                <span class="size-3 shrink-0 rounded-full {{ $this->colorDotClass($board->color) }}"></span>
                <flux:heading size="xl" level="1" class="truncate">{{ $board->nombre }}</flux:heading>
            </div>

            @if ($board->descripcion)
                <p class="text-sm text-zinc-500 dark:text-zinc-400 max-w-2xl">
                    {{ $board->descripcion }}
                </p>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <flux:button variant="outline" icon="view-columns" wire:click="$set('showAddColumn', true)">
                Añadir columna
            </flux:button>
            <flux:button variant="primary" icon="plus" wire:click="abrirModalCrearTarjeta">
                Nueva tarea
            </flux:button>
        </div>
    </div>

    <!-- Barra compacta de filtros -->
    <div class="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between rounded-xl border border-zinc-200 dark:border-zinc-700/80 bg-zinc-50/70 dark:bg-zinc-900/50 p-2.5">
        <div class="w-full lg:max-w-xs">
            <flux:input
                wire:model.live.debounce.250ms="search"
                placeholder="Buscar tarjetas..."
                icon="magnifying-glass"
                size="sm"
                clearable
            />
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:select wire:model.live="filtroPrioridad" size="sm" class="w-full sm:w-36">
                <option value="todas">Prioridad: Todas</option>
                <option value="urgente">Urgente</option>
                <option value="alta">Alta</option>
                <option value="media">Media</option>
                <option value="baja">Baja</option>
            </flux:select>

            <flux:select wire:model.live="filtroAsignado" size="sm" class="w-full sm:w-44">
                <option value="todos">Responsable: Todos</option>
                <option value="sin_asignar">Sin asignar</option>
                @foreach ($this->usuariosAsignables as $u)
                    <option value="{{ $u->id }}">{{ $u->nombreCompleto() ?: $u->email }}</option>
                @endforeach
            </flux:select>

            <button
                type="button"
                wire:click="$toggle('soloVencidas')"
                class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs font-medium transition-colors cursor-pointer {{ $soloVencidas ? 'border-rose-300 bg-rose-50 text-rose-700 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300' : 'border-zinc-200 bg-white text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300' }}"
            >
                <flux:icon name="clock" class="size-3.5" />
                Vencidas
            </button>

            @if ($this->tieneFiltrosActivos)
                <flux:button size="sm" variant="ghost" wire:click="limpiarFiltros">
                    Limpiar
                </flux:button>
            @endif
        </div>
    </div>

    <!-- Canvas Kanban Horizontal -->
    <div class="overflow-x-auto pb-4 kanban-scroll">
        <flux:kanban class="items-start min-w-max">
            @foreach ($this->columns as $colIndex => $column)
                <flux:kanban.column
                    wire:key="kanban-col-{{ $column->id }}"
                    class="w-80 shrink-0 rounded-xl bg-zinc-100/90 dark:bg-zinc-900/90 border border-zinc-200/80 dark:border-zinc-800"
                >
                    <flux:kanban.column.header>
                        <div class="flex items-center gap-2 min-w-0">
                            <span class="size-2 shrink-0 rounded-full {{ $this->colorDotClass($column->color) }}"></span>
                            <span class="font-semibold text-sm text-zinc-900 dark:text-zinc-100 truncate">
                                {{ $column->nombre }}
                            </span>
                            <span class="inline-flex items-center justify-center rounded-md bg-zinc-200/80 dark:bg-zinc-800 px-1.5 py-0.5 text-[11px] font-medium text-zinc-600 dark:text-zinc-400 tabular-nums">
                                {{ $column->cards->count() }}
                            </span>
                        </div>

                        <x-slot name="actions">
                            <flux:button
                                size="xs"
                                variant="ghost"
                                icon="plus"
                                wire:click="iniciarQuickAdd({{ $column->id }})"
                                title="Añadir tarea en {{ $column->nombre }}"
                            />

                            <flux:dropdown position="bottom" align="end">
                                <flux:button size="xs" variant="ghost" icon="ellipsis-horizontal" aria-label="Opciones de columna" />
                                <flux:menu>
                                    <flux:menu.item icon="plus" wire:click="abrirModalCrearTarjeta({{ $column->id }})">
                                        Nueva tarea completa
                                    </flux:menu.item>
                                    <flux:menu.item icon="pencil-square" wire:click="abrirModalEditarColumna({{ $column->id }})">
                                        Editar columna
                                    </flux:menu.item>
                                    @if ($colIndex > 0)
                                        <flux:menu.item icon="arrow-left" wire:click="moverColumna({{ $column->id }}, 'izquierda')">
                                            Mover a la izquierda
                                        </flux:menu.item>
                                    @endif
                                    @if ($colIndex < $this->columns->count() - 1)
                                        <flux:menu.item icon="arrow-right" wire:click="moverColumna({{ $column->id }}, 'derecha')">
                                            Mover a la derecha
                                        </flux:menu.item>
                                    @endif
                                    <flux:menu.separator />
                                    <flux:menu.item icon="trash" variant="danger" wire:click="solicitarEliminarColumna({{ $column->id }})">
                                        Eliminar columna
                                    </flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </x-slot>
                    </flux:kanban.column.header>

                    <!-- Zona droppable con Livewire 4 wire:sort (delay táctil en móvil para priorizar scroll y drag 360° en body) -->
                    <flux:kanban.column.cards
                        wire:sort="moverTarea"
                        wire:sort:group="kanban-cards"
                        wire:sort:group-id="{{ $column->id }}"
                        x-sort:config="{ delay: 300, delayOnTouchOnly: true, touchStartThreshold: 5, supportPointer: false, fallbackOnBody: true, fallbackTolerance: 3, chosenClass: 'kanban-card-dragging' }"
                        class="min-h-[3.5rem] max-h-[65dvh] sm:max-h-[calc(100dvh-20rem)] overflow-y-auto overscroll-y-contain kanban-scroll"
                    >
                        @forelse ($column->cards as $card)
                            @php
                                $esDone = $column->is_done || $card->completed_at !== null;
                            @endphp
                            <flux:kanban.card
                                wire:key="kanban-card-{{ $card->id }}"
                                wire:sort:item="{{ $card->id }}"
                                wire:click="abrirTarjeta({{ $card->id }})"
                                class="group cursor-pointer select-none kanban-card-touch rounded-lg p-3.5 ring-1 shadow-none transition-colors {{ $this->cardSurfaceClasses($card->color) }}"
                            >
                                <!-- Prioridad / Estado superior -->
                                @if (in_array($card->prioridad, ['alta', 'urgente'], true) || $card->es_vencida)
                                    <div class="mb-2 flex items-center gap-1.5 flex-wrap">
                                        @if (in_array($card->prioridad, ['alta', 'urgente'], true))
                                            <flux:badge size="sm" color="{{ $this->prioridadBadgeColor($card->prioridad) }}">
                                                {{ ucfirst($card->prioridad) }}
                                            </flux:badge>
                                        @endif
                                        @if ($card->es_vencida)
                                            <flux:badge size="sm" color="red">
                                                Vencida
                                            </flux:badge>
                                        @endif
                                    </div>
                                @endif

                                <!-- Título -->
                                <div class="text-sm font-medium leading-snug {{ $esDone ? 'text-zinc-500 dark:text-zinc-400 line-through' : 'text-zinc-900 dark:text-zinc-100' }}">
                                    {{ $card->titulo }}
                                </div>

                                <!-- Descripción preview opcional -->
                                @if ($card->descripcion)
                                    <p class="mt-1.5 line-clamp-2 text-xs text-zinc-500 dark:text-zinc-400 leading-relaxed">
                                        {{ $card->descripcion }}
                                    </p>
                                @endif

                                <!-- Footer metadatos -->
                                <div class="mt-3 flex items-center justify-between gap-2 pt-2 border-t {{ $this->cardDividerClasses($card->color) }}">
                                    <div class="flex items-center gap-2.5 text-[11px] tabular-nums">
                                        @if ($card->fecha_limite)
                                            <span class="inline-flex items-center gap-1 font-medium {{ $esDone ? 'text-emerald-600 dark:text-emerald-400' : ($card->es_vencida ? 'text-rose-600 dark:text-rose-400' : ($card->vence_pronto ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-500 dark:text-zinc-400')) }}">
                                                <flux:icon name="calendar" class="size-3.5" />
                                                {{ $card->fecha_limite->format('d/m/Y') }}
                                            </span>
                                        @endif

                                        @if ($card->logs_count > 0)
                                            <span class="inline-flex items-center gap-1 text-zinc-400 dark:text-zinc-500" title="Logs registrados">
                                                <flux:icon name="chat-bubble-left" class="size-3.5" />
                                                {{ $card->logs_count }}
                                            </span>
                                        @endif
                                    </div>

                                    @if ($card->asignado)
                                        <div
                                            title="{{ $card->asignado->nombreCompleto() ?: $card->asignado->email }}"
                                            class="flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-100 dark:bg-zinc-700 text-[10px] font-semibold text-zinc-700 dark:text-zinc-200"
                                        >
                                            {{ $card->asignado->initials() }}
                                        </div>
                                    @endif
                                </div>
                            </flux:kanban.card>
                        @empty
                            <div class="flex items-center justify-center rounded-lg border border-dashed border-zinc-300/80 dark:border-zinc-700/70 py-5 text-xs text-zinc-400 dark:text-zinc-500">
                                Sin tareas aquí
                            </div>
                        @endforelse
                    </flux:kanban.column.cards>

                    <!-- Footer: Quick Add inline -->
                    <flux:kanban.column.footer>
                        @if ($addingCardColumnId === $column->id)
                            <form wire:submit="guardarQuickCard" class="space-y-2 rounded-lg bg-white dark:bg-zinc-800 p-2.5 ring-1 ring-zinc-300 dark:ring-zinc-600">
                                <textarea
                                    wire:model="quickCardTitle"
                                    rows="2"
                                    autofocus
                                    placeholder="Título de la tarea..."
                                    x-on:keydown.enter.prevent="if (!$event.shiftKey) { $wire.guardarQuickCard(); }"
                                    x-on:keydown.escape="$wire.cancelarQuickAdd()"
                                    class="w-full resize-none border-0 bg-transparent p-0 text-sm text-zinc-900 dark:text-zinc-100 placeholder:text-zinc-400 focus:outline-none focus:ring-0"
                                ></textarea>
                                <div class="flex items-center justify-end gap-1.5">
                                    <flux:button size="xs" variant="ghost" wire:click="cancelarQuickAdd">
                                        Cancelar
                                    </flux:button>
                                    <flux:button size="xs" variant="primary" type="submit">
                                        Añadir
                                    </flux:button>
                                </div>
                            </form>
                        @else
                            <button
                                type="button"
                                wire:click="iniciarQuickAdd({{ $column->id }})"
                                class="flex w-full items-center gap-1.5 rounded-lg px-2.5 py-2 text-xs font-medium text-zinc-500 hover:bg-zinc-200/70 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-200 transition-colors cursor-pointer"
                            >
                                <flux:icon name="plus" class="size-4" />
                                Añadir tarea
                            </button>
                        @endif
                    </flux:kanban.column.footer>
                </flux:kanban.column>
            @endforeach

            <!-- Slot Añadir Columna -->
            <div class="w-80 shrink-0">
                @if ($showAddColumn)
                    <form
                        wire:submit="crearColumna"
                        class="space-y-3 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-4"
                    >
                        <flux:input
                            label="Nombre de la columna"
                            wire:model="newColumnName"
                            placeholder="ej. En revisión, Bloqueadas..."
                            size="sm"
                            autofocus
                            required
                        />

                        <div>
                            <flux:label>Color</flux:label>
                            <div class="mt-1.5 flex items-center gap-1.5">
                                @foreach (KanbanBoard::COLORES as $colorKey => $colorLabel)
                                    <button
                                        type="button"
                                        wire:click="$set('newColumnColor', '{{ $colorKey }}')"
                                        title="{{ $colorLabel }}"
                                        class="size-6 rounded-full cursor-pointer {{ $this->colorDotClass($colorKey) }} {{ $newColumnColor === $colorKey ? 'ring-2 ring-offset-2 ring-zinc-900 dark:ring-white dark:ring-offset-zinc-900' : 'opacity-70 hover:opacity-100' }}"
                                    ></button>
                                @endforeach
                            </div>
                        </div>

                        <flux:checkbox
                            label="Marcar tareas como finalizadas al mover aquí"
                            wire:model="newColumnIsDone"
                        />

                        <div class="flex items-center justify-end gap-2 pt-1">
                            <flux:button size="xs" variant="ghost" wire:click="$set('showAddColumn', false)">
                                Cancelar
                            </flux:button>
                            <flux:button size="xs" variant="primary" type="submit">
                                Crear columna
                            </flux:button>
                        </div>
                    </form>
                @else
                    <button
                        type="button"
                        wire:click="$set('showAddColumn', true)"
                        class="flex w-full items-center justify-center gap-2 rounded-xl border border-dashed border-zinc-300 dark:border-zinc-700 bg-zinc-50/60 dark:bg-zinc-900/40 px-4 py-3.5 text-sm font-medium text-zinc-600 hover:border-zinc-400 hover:bg-zinc-100/70 hover:text-zinc-900 dark:text-zinc-400 dark:hover:border-zinc-600 dark:hover:bg-zinc-800/60 dark:hover:text-zinc-100 transition-colors cursor-pointer"
                    >
                        <flux:icon name="plus" class="size-4" />
                        Añadir columna
                    </button>
                @endif
            </div>
        </flux:kanban>
    </div>

    <!-- Modal Crear Tarjeta Completa -->
    <flux:modal wire:model="showModalCreateCard" class="w-full max-w-xl p-5 sm:p-6">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">Nueva tarea</flux:heading>
                <flux:subheading>Agrega una tarjeta al tablero {{ $board->nombre }}.</flux:subheading>
            </div>

            <form wire:submit="crearTarjetaCompleta" class="space-y-4">
                <flux:input
                    label="Título"
                    wire:model="createTitulo"
                    placeholder="ej. Configurar respaldo automático de servidores"
                    required
                />

                <flux:textarea
                    label="Descripción (opcional)"
                    wire:model="createDescripcion"
                    placeholder="Contexto, alcance o notas iniciales..."
                    rows="3"
                />

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:select label="Columna" wire:model="createColumnId">
                        @foreach ($this->columns as $colOpt)
                            <option value="{{ $colOpt->id }}">{{ $colOpt->nombre }}</option>
                        @endforeach
                    </flux:select>

                    <flux:select label="Prioridad" wire:model="createPrioridad">
                        <option value="baja">Baja</option>
                        <option value="media">Media</option>
                        <option value="alta">Alta</option>
                        <option value="urgente">Urgente</option>
                    </flux:select>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:input
                        type="date"
                        label="Fecha límite (opcional)"
                        wire:model="createFechaLimite"
                    />

                    <flux:select label="Responsable (opcional)" wire:model="createAsignadoA">
                        <option value="">Sin asignar</option>
                        @foreach ($this->usuariosAsignables as $u)
                            <option value="{{ $u->id }}">{{ $u->nombreCompleto() ?: $u->email }}</option>
                        @endforeach
                    </flux:select>
                </div>

                <div>
                    <flux:label>Color de tarjeta</flux:label>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        @foreach (KanbanCard::COLORES as $colorKey => $colorLabel)
                            <button
                                type="button"
                                wire:click="$set('createColor', '{{ $colorKey }}')"
                                title="{{ $colorLabel }}"
                                aria-label="Color {{ $colorLabel }}"
                                class="flex size-7 items-center justify-center rounded-full border transition-transform cursor-pointer {{ $this->cardSwatchClasses($colorKey) }} {{ $createColor === $colorKey ? 'ring-2 ring-offset-2 ring-zinc-900 dark:ring-white dark:ring-offset-zinc-900 scale-105' : 'opacity-80 hover:opacity-100' }}"
                            >
                                @if ($createColor === $colorKey)
                                    <flux:icon name="check" class="size-3.5 text-zinc-900 dark:text-white" />
                                @endif
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="flex flex-col-reverse sm:flex-row items-center justify-end gap-2 pt-2">
                    <flux:button variant="ghost" class="w-full sm:w-auto" wire:click="$set('showModalCreateCard', false)">
                        Cancelar
                    </flux:button>
                    <flux:button variant="primary" type="submit" class="w-full sm:w-auto">
                        Crear tarea
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <!-- Modal Detalle de Tarjeta + Logs de Actividad -->
    <flux:modal wire:model="showModalCard" class="w-full max-w-4xl max-h-[90vh] overflow-y-auto p-5 sm:p-6">
        @if ($this->activeCard)
            @php $card = $this->activeCard; @endphp
            <div class="space-y-6">
                <!-- Header de la tarjeta -->
                <div class="flex items-start justify-between gap-4 pr-6">
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                            <span class="size-2 rounded-full {{ $this->colorDotClass($card->column?->color ?? 'zinc') }}"></span>
                            <span>{{ $card->column?->nombre }}</span>
                            <span>·</span>
                            <span class="tabular-nums">#{{ $card->id }}</span>
                        </div>
                        <flux:heading size="lg">Detalle de tarea</flux:heading>
                    </div>
                </div>

                <!-- Grid 2 columnas: Contenido & Logs (izq) / Propiedades (der) -->
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <!-- Columna Principal (8/12) -->
                    <div class="lg:col-span-8 space-y-6">
                        <form wire:submit="guardarCambiosTarjeta" class="space-y-4">
                            <flux:input
                                label="Título"
                                wire:model="cardTitulo"
                                required
                            />

                            <flux:textarea
                                label="Descripción (opcional)"
                                wire:model="cardDescripcion"
                                placeholder="Añade detalles, pasos o referencias de esta tarea..."
                                rows="4"
                            />

                            <div class="flex items-center justify-end">
                                <flux:button size="sm" variant="primary" type="submit">
                                    Guardar cambios
                                </flux:button>
                            </div>
                        </form>

                        <!-- Sección de Logs / Bitácora de la Tarea -->
                        <div class="space-y-4 border-t border-zinc-200 dark:border-zinc-800 pt-5">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <flux:icon name="chat-bubble-left-ellipsis" class="size-4 text-zinc-500" />
                                    <flux:heading size="base">Logs de la tarea</flux:heading>
                                    <span class="rounded-md bg-zinc-100 dark:bg-zinc-800 px-1.5 py-0.5 text-[11px] font-medium text-zinc-600 dark:text-zinc-400 tabular-nums">
                                        {{ $card->logs->count() }}
                                    </span>
                                </div>
                            </div>

                            <!-- Composer de nuevo log -->
                            <form wire:submit="agregarLog" class="space-y-2">
                                <flux:textarea
                                    wire:model="nuevoLog"
                                    placeholder="Registra un avance, decisión técnica o nota... (Ctrl/Cmd + Enter para guardar)"
                                    rows="2"
                                    x-on:keydown.meta.enter.prevent="$wire.agregarLog()"
                                    x-on:keydown.ctrl.enter.prevent="$wire.agregarLog()"
                                />
                                <div class="flex items-center justify-end">
                                    <flux:button size="sm" variant="outline" icon="paper-airplane" type="submit">
                                        Registrar log
                                    </flux:button>
                                </div>
                            </form>

                            <!-- Timeline de logs -->
                            <div class="space-y-3 max-h-72 overflow-y-auto pr-1 kanban-scroll">
                                @forelse ($card->logs as $log)
                                    @if ($log->tipo === 'sistema')
                                        <div wire:key="card-log-{{ $log->id }}" class="flex items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400 py-1">
                                            <span class="size-1.5 shrink-0 rounded-full bg-zinc-300 dark:bg-zinc-600"></span>
                                            <span class="font-medium text-zinc-700 dark:text-zinc-300">
                                                {{ $log->user ? ($log->user->nombreCompleto() ?: $log->user->email) : 'Sistema' }}
                                            </span>
                                            <span>{{ $log->contenido }}</span>
                                            <span class="ml-auto shrink-0 text-[11px] text-zinc-400 tabular-nums" title="{{ $log->created_at->format('d/m/Y H:i') }}">
                                                {{ $log->created_at->diffForHumans() }}
                                            </span>
                                        </div>
                                    @else
                                        <div wire:key="card-log-{{ $log->id }}" class="rounded-xl border border-zinc-200 dark:border-zinc-700/80 bg-zinc-50/70 dark:bg-zinc-800/50 p-3 space-y-1.5">
                                            <div class="flex items-center justify-between gap-2">
                                                <div class="flex items-center gap-2 min-w-0">
                                                    <div class="flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-200 dark:bg-zinc-700 text-[10px] font-semibold text-zinc-700 dark:text-zinc-200">
                                                        {{ $log->user ? $log->user->initials() : 'S' }}
                                                    </div>
                                                    <span class="text-xs font-semibold text-zinc-900 dark:text-zinc-100 truncate">
                                                        {{ $log->user ? ($log->user->nombreCompleto() ?: $log->user->email) : 'Sistema' }}
                                                    </span>
                                                    <span class="text-[11px] text-zinc-400 tabular-nums" title="{{ $log->created_at->format('d/m/Y H:i') }}">
                                                        {{ $log->created_at->format('d/m/Y H:i') }}
                                                    </span>
                                                </div>

                                                @if ($log->user_id === auth()->id() || $board->puedeAdministrar(auth()->user()))
                                                    <button
                                                        type="button"
                                                        wire:click="eliminarLog({{ $log->id }})"
                                                        class="text-zinc-400 hover:text-rose-600 dark:hover:text-rose-400 transition-colors cursor-pointer"
                                                        title="Eliminar log"
                                                    >
                                                        <flux:icon name="trash" class="size-3.5" />
                                                    </button>
                                                @endif
                                            </div>
                                            <p class="whitespace-pre-line text-sm text-zinc-700 dark:text-zinc-200 leading-relaxed pl-8">
                                                {{ $log->contenido }}
                                            </p>
                                        </div>
                                    @endif
                                @empty
                                    <p class="text-xs text-zinc-400 dark:text-zinc-500 py-2">
                                        Aún no hay logs registrados en esta tarea.
                                    </p>
                                @endforelse
                            </div>
                        </div>
                    </div>

                    <!-- Columna Lateral de Propiedades (4/12) -->
                    <div class="lg:col-span-4 space-y-4 rounded-xl border border-zinc-200 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-900/60 p-4 h-fit">
                        <flux:select label="Columna" wire:model="cardColumnId" wire:change="guardarCambiosTarjeta" size="sm">
                            @foreach ($this->columns as $colOpt)
                                <option value="{{ $colOpt->id }}">{{ $colOpt->nombre }}</option>
                            @endforeach
                        </flux:select>

                        <flux:select label="Prioridad" wire:model="cardPrioridad" wire:change="guardarCambiosTarjeta" size="sm">
                            <option value="baja">Baja</option>
                            <option value="media">Media</option>
                            <option value="alta">Alta</option>
                            <option value="urgente">Urgente</option>
                        </flux:select>

                        <div class="space-y-1">
                            <flux:input
                                type="date"
                                label="Fecha límite (opcional)"
                                wire:model="cardFechaLimite"
                                wire:change="guardarCambiosTarjeta"
                                size="sm"
                            />
                            @if ($cardFechaLimite)
                                <button
                                    type="button"
                                    wire:click="$set('cardFechaLimite', null); guardarCambiosTarjeta()"
                                    class="text-[11px] text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200 underline cursor-pointer"
                                >
                                    Quitar fecha límite
                                </button>
                            @endif
                        </div>

                        <flux:select label="Responsable" wire:model="cardAsignadoA" wire:change="guardarCambiosTarjeta" size="sm">
                            <option value="">Sin asignar</option>
                            @foreach ($this->usuariosAsignables as $u)
                                <option value="{{ $u->id }}">{{ $u->nombreCompleto() ?: $u->email }}</option>
                            @endforeach
                        </flux:select>

                        <div class="space-y-1.5">
                            <flux:label>Color de tarjeta</flux:label>
                            <div class="flex flex-wrap items-center gap-1.5">
                                @foreach (KanbanCard::COLORES as $colorKey => $colorLabel)
                                    <button
                                        type="button"
                                        wire:click="cambiarColorTarjeta('{{ $colorKey }}')"
                                        title="{{ $colorLabel }}"
                                        aria-label="Color {{ $colorLabel }}"
                                        class="flex size-6 items-center justify-center rounded-full border transition-transform cursor-pointer {{ $this->cardSwatchClasses($colorKey) }} {{ $cardColor === $colorKey ? 'ring-2 ring-offset-2 ring-zinc-900 dark:ring-white dark:ring-offset-zinc-900 scale-105' : 'opacity-80 hover:opacity-100' }}"
                                    >
                                        @if ($cardColor === $colorKey)
                                            <flux:icon name="check" class="size-3 text-zinc-900 dark:text-white" />
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        <div class="space-y-1.5 border-t border-zinc-200 dark:border-zinc-800 pt-3 text-xs text-zinc-500 dark:text-zinc-400">
                            <div class="flex items-center justify-between gap-2">
                                <span>Creada por</span>
                                <span class="font-medium text-zinc-700 dark:text-zinc-300 truncate max-w-[140px]">
                                    {{ $card->creador?->nombreCompleto() ?: $card->creador?->email }}
                                </span>
                            </div>
                            <div class="flex items-center justify-between gap-2 tabular-nums">
                                <span>Creada el</span>
                                <span class="font-medium text-zinc-700 dark:text-zinc-300">
                                    {{ $card->created_at->format('d/m/Y H:i') }}
                                </span>
                            </div>
                            @if ($card->completed_at)
                                <div class="flex items-center justify-between gap-2 tabular-nums">
                                    <span>Finalizada</span>
                                    <span class="font-medium text-emerald-600 dark:text-emerald-400">
                                        {{ $card->completed_at->format('d/m/Y H:i') }}
                                    </span>
                                </div>
                            @endif
                        </div>

                        <div class="border-t border-zinc-200 dark:border-zinc-800 pt-3">
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="w-full text-rose-600 hover:text-rose-700 dark:text-rose-400"
                                wire:click="solicitarEliminarTarjeta"
                            >
                                Eliminar tarjeta
                            </flux:button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </flux:modal>

    <!-- Modal Editar Columna -->
    <flux:modal wire:model="showModalEditColumn" class="w-full max-w-md p-6">
        <div class="space-y-4">
            <flux:heading size="lg">Editar columna</flux:heading>

            <form wire:submit="guardarColumna" class="space-y-4">
                <flux:input label="Nombre" wire:model="editColumnName" required />

                <div>
                    <flux:label>Color</flux:label>
                    <div class="mt-2 flex items-center gap-2">
                        @foreach (KanbanBoard::COLORES as $colorKey => $colorLabel)
                            <button
                                type="button"
                                wire:click="$set('editColumnColor', '{{ $colorKey }}')"
                                title="{{ $colorLabel }}"
                                class="size-7 rounded-full cursor-pointer {{ $this->colorDotClass($colorKey) }} {{ $editColumnColor === $colorKey ? 'ring-2 ring-offset-2 ring-zinc-900 dark:ring-white dark:ring-offset-zinc-900' : 'opacity-70 hover:opacity-100' }}"
                            ></button>
                        @endforeach
                    </div>
                </div>

                <flux:checkbox
                    label="Marcar tareas como finalizadas al mover a esta columna"
                    wire:model="editColumnIsDone"
                />

                <div class="flex items-center justify-end gap-2 pt-2">
                    <flux:button variant="ghost" wire:click="$set('showModalEditColumn', false)">Cancelar</flux:button>
                    <flux:button variant="primary" type="submit">Guardar</flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <!-- Modal Confirmar Eliminar Columna -->
    <flux:modal wire:model="showModalDeleteColumn" class="w-full max-w-md p-6">
        <div class="space-y-4">
            <div class="flex items-start gap-3">
                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-600 dark:text-rose-400">
                    <flux:icon name="exclamation-triangle" class="size-5" />
                </div>
                <div>
                    <flux:heading size="lg">¿Eliminar columna?</flux:heading>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Se eliminará la columna <strong>{{ $deletingColumnName }}</strong>.
                        @if ($deletingColumnCardsCount > 0)
                            Sus {{ $deletingColumnCardsCount }} tarjeta(s) se moverán automáticamente a la primera columna disponible para no perder información.
                        @endif
                    </p>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-2">
                <flux:button variant="ghost" wire:click="$set('showModalDeleteColumn', false)">Cancelar</flux:button>
                <flux:button variant="danger" wire:click="confirmarEliminarColumna">Eliminar columna</flux:button>
            </div>
        </div>
    </flux:modal>

    <!-- Modal Confirmar Eliminar Tarjeta -->
    <flux:modal wire:model="showModalDeleteCard" class="w-full max-w-md p-6">
        <div class="space-y-4">
            <div class="flex items-start gap-3">
                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-600 dark:text-rose-400">
                    <flux:icon name="exclamation-triangle" class="size-5" />
                </div>
                <div>
                    <flux:heading size="lg">¿Eliminar tarjeta?</flux:heading>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Esta tarjeta y sus logs dejarán de mostrarse en el tablero.
                    </p>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-2">
                <flux:button variant="ghost" wire:click="$set('showModalDeleteCard', false)">Cancelar</flux:button>
                <flux:button variant="danger" wire:click="confirmarEliminarTarjeta">Eliminar tarjeta</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
