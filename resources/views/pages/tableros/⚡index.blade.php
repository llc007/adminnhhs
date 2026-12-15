<?php

use App\Models\KanbanBoard;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Spatie\Permission\Models\Role;

new #[Title('Tableros')] class extends Component
{
    #[Url]
    public string $search = '';

    #[Url]
    public string $areaFiltro = 'todas';

    // Modal Crear / Editar Tablero
    public bool $showModalBoard = false;

    public ?int $editingBoardId = null;

    public string $nombre = '';

    public string $descripcion = '';

    public string $area = 'TI';

    public string $color = 'indigo';

    public ?string $rol_acceso = null;

    /** @var array<int, int> */
    public array $miembrosSeleccionados = [];

    public string $buscarMiembro = '';

    // Confirmación de eliminación
    public bool $showModalEliminar = false;

    public ?int $deletingBoardId = null;

    public string $deletingBoardNombre = '';

    public function mount(): void
    {
        $this->authorize('viewAny', KanbanBoard::class);
    }

    #[Computed]
    public function boards(): Collection
    {
        return KanbanBoard::query()
            ->accesiblePara(auth()->user())
            ->with(['creador', 'members'])
            ->withCount([
                'cards as total_cards_count',
                'cards as completed_cards_count' => fn ($q) => $q->whereNotNull('completed_at'),
                'columns',
            ])
            ->when(trim($this->search) !== '', function ($q): void {
                $search = trim($this->search);
                $q->where(function ($sub) use ($search): void {
                    $sub->where('nombre', 'like', "%{$search}%")
                        ->orWhere('descripcion', 'like', "%{$search}%")
                        ->orWhere('area', 'like', "%{$search}%");
                });
            })
            ->when($this->areaFiltro !== 'todas', fn ($q) => $q->where('area', $this->areaFiltro))
            ->orderBy('area')
            ->orderByDesc('updated_at')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function areasDisponibles(): array
    {
        $enUso = KanbanBoard::query()
            ->accesiblePara(auth()->user())
            ->distinct()
            ->pluck('area')
            ->filter()
            ->values()
            ->all();

        return array_values(array_unique(array_merge($enUso, KanbanBoard::AREAS)));
    }

    #[Computed]
    public function usuariosDisponibles(): Collection
    {
        $schoolId = auth()->user()?->current_school_id;

        return User::query()
            ->when($schoolId, function ($q) use ($schoolId): void {
                $q->where(function ($sub) use ($schoolId): void {
                    $sub->where('current_school_id', $schoolId)
                        ->orWhereHas('schools', fn ($s) => $s->where('schools.id', $schoolId));
                });
            })
            ->whereDoesntHave('roles', fn ($r) => $r->where('name', 'estudiante'))
            ->when(trim($this->buscarMiembro) !== '', function ($q): void {
                $term = trim($this->buscarMiembro);
                $q->where(function ($sub) use ($term): void {
                    $sub->where('nombres', 'like', "%{$term}%")
                        ->orWhere('apellido_pat', 'like', "%{$term}%")
                        ->orWhere('email', 'like', "%{$term}%");
                });
            })
            ->orderBy('nombres')
            ->orderBy('apellido_pat')
            ->limit(60)
            ->get();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function rolesDisponibles(): array
    {
        return Role::query()
            ->where('name', '!=', 'estudiante')
            ->orderBy('name')
            ->pluck('name')
            ->unique()
            ->values()
            ->all();
    }

    public function abrirModalCrear(?string $areaPreseleccionada = null): void
    {
        $this->authorize('create', KanbanBoard::class);
        $this->resetValidation();
        $this->editingBoardId = null;
        $this->nombre = '';
        $this->descripcion = '';
        $this->area = $areaPreseleccionada && in_array($areaPreseleccionada, KanbanBoard::AREAS, true)
            ? $areaPreseleccionada
            : ($this->areaFiltro !== 'todas' ? $this->areaFiltro : 'TI');
        $this->color = 'indigo';
        $this->rol_acceso = null;
        $this->miembrosSeleccionados = [auth()->id()];
        $this->buscarMiembro = '';
        $this->showModalBoard = true;
    }

    public function abrirModalEditar(int $boardId): void
    {
        $board = KanbanBoard::with('members')->findOrFail($boardId);
        $this->authorize('update', $board);

        $this->resetValidation();
        $this->editingBoardId = $board->id;
        $this->nombre = $board->nombre;
        $this->descripcion = $board->descripcion ?? '';
        $this->area = $board->area;
        $this->color = $board->color;
        $this->rol_acceso = $board->rol_acceso;
        $this->miembrosSeleccionados = $board->members->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->buscarMiembro = '';
        $this->showModalBoard = true;
    }

    public function guardarTablero(): void
    {
        $this->validate([
            'nombre' => 'required|string|max:120',
            'descripcion' => 'nullable|string|max:1000',
            'area' => 'required|string|max:60',
            'color' => 'required|in:'.implode(',', array_keys(KanbanBoard::COLORES)),
            'rol_acceso' => 'nullable|string|max:60',
            'miembrosSeleccionados' => 'array',
            'miembrosSeleccionados.*' => 'integer|exists:users,id',
        ], [
            'nombre.required' => 'Ingresa un nombre para el tablero.',
        ]);

        $rolAcceso = $this->rol_acceso !== '' ? $this->rol_acceso : null;
        $miembrosIds = array_values(array_unique(array_map('intval', $this->miembrosSeleccionados)));

        if ($this->editingBoardId) {
            $board = KanbanBoard::findOrFail($this->editingBoardId);
            $this->authorize('update', $board);

            DB::transaction(function () use ($board, $rolAcceso, $miembrosIds): void {
                $board->update([
                    'nombre' => trim($this->nombre),
                    'descripcion' => trim($this->descripcion) !== '' ? trim($this->descripcion) : null,
                    'area' => $this->area,
                    'color' => $this->color,
                    'rol_acceso' => $rolAcceso,
                ]);

                $syncData = [];
                foreach ($miembrosIds as $uid) {
                    $syncData[$uid] = ['rol' => $uid === $board->creado_por ? 'admin' : 'miembro'];
                }
                $board->members()->sync($syncData);
            });

            Flux::toast('Tablero actualizado correctamente.');
            $this->showModalBoard = false;

            return;
        }

        $this->authorize('create', KanbanBoard::class);

        $board = DB::transaction(function () use ($rolAcceso, $miembrosIds): KanbanBoard {
            $board = KanbanBoard::create([
                'nombre' => trim($this->nombre),
                'descripcion' => trim($this->descripcion) !== '' ? trim($this->descripcion) : null,
                'area' => $this->area,
                'color' => $this->color,
                'rol_acceso' => $rolAcceso,
                'creado_por' => auth()->id(),
            ]);

            $board->crearColumnasPorDefecto();

            $syncData = [auth()->id() => ['rol' => 'admin']];
            foreach ($miembrosIds as $uid) {
                if ($uid !== auth()->id()) {
                    $syncData[$uid] = ['rol' => 'miembro'];
                }
            }
            $board->members()->sync($syncData);

            return $board;
        });

        $this->showModalBoard = false;
        Flux::toast('Tablero creado con columnas iniciales.');

        $this->redirect(route('tableros.show', $board), navigate: true);
    }

    public function solicitarEliminar(int $boardId): void
    {
        $board = KanbanBoard::findOrFail($boardId);
        $this->authorize('delete', $board);

        $this->deletingBoardId = $board->id;
        $this->deletingBoardNombre = $board->nombre;
        $this->showModalEliminar = true;
    }

    public function confirmarEliminar(): void
    {
        if (! $this->deletingBoardId) {
            return;
        }

        $board = KanbanBoard::findOrFail($this->deletingBoardId);
        $this->authorize('delete', $board);
        $board->delete();

        $this->showModalEliminar = false;
        $this->deletingBoardId = null;
        $this->deletingBoardNombre = '';

        Flux::toast('Tablero eliminado correctamente.');
    }

    public function colorDotClass(string $color): string
    {
        return match ($color) {
            'sky' => 'bg-sky-500',
            'indigo' => 'bg-indigo-500',
            'emerald' => 'bg-emerald-500',
            'amber' => 'bg-amber-500',
            'rose' => 'bg-rose-500',
            'violet' => 'bg-violet-500',
            default => 'bg-zinc-500',
        };
    }
}; ?>

<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">Tableros</flux:heading>
            <flux:subheading>
                Organiza proyectos y tareas puntuales por área en formato Kanban.
            </flux:subheading>
        </div>

        @can('create', \App\Models\KanbanBoard::class)
            <div class="flex items-center gap-2">
                <flux:button variant="primary" icon="plus" wire:click="abrirModalCrear">
                    Nuevo Tablero
                </flux:button>
            </div>
        @endcan
    </div>

    <!-- Barra de búsqueda y filtro por área -->
    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div class="w-full lg:max-w-sm">
            <flux:input
                wire:model.live.debounce.250ms="search"
                placeholder="Buscar por nombre, descripción o área..."
                icon="magnifying-glass"
                clearable
            />
        </div>

        <div class="flex items-center gap-1.5 overflow-x-auto pb-1 kanban-scroll">
            <button
                type="button"
                wire:click="$set('areaFiltro', 'todas')"
                class="px-3 py-1.5 rounded-lg text-xs font-medium whitespace-nowrap transition-colors cursor-pointer {{ $areaFiltro === 'todas' ? 'bg-zinc-900 text-white dark:bg-zinc-100 dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}"
            >
                Todas
            </button>
            @foreach ($this->areasDisponibles as $areaItem)
                <button
                    type="button"
                    wire:click="$set('areaFiltro', '{{ $areaItem }}')"
                    class="px-3 py-1.5 rounded-lg text-xs font-medium whitespace-nowrap transition-colors cursor-pointer {{ $areaFiltro === $areaItem ? 'bg-zinc-900 text-white dark:bg-zinc-100 dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}"
                >
                    {{ $areaItem }}
                </button>
            @endforeach
        </div>
    </div>

    <!-- Listado de Tableros -->
    @if ($this->boards->isEmpty())
        <div class="rounded-2xl border border-dashed border-zinc-300 dark:border-zinc-700 bg-zinc-50/50 dark:bg-zinc-900/40 px-6 py-16 text-center">
            <div class="mx-auto mb-4 flex size-12 items-center justify-center rounded-xl bg-zinc-200/70 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300">
                <flux:icon name="view-columns" class="size-6" />
            </div>
            <flux:heading size="lg">
                {{ trim($search) !== '' || $areaFiltro !== 'todas' ? 'No se encontraron tableros' : 'Aún no hay tableros creados' }}
            </flux:heading>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-zinc-500 dark:text-zinc-400">
                {{ trim($search) !== '' || $areaFiltro !== 'todas'
                    ? 'Prueba limpiando los filtros o crea un tablero nuevo para esta área.'
                    : 'Crea tu primer tablero Kanban con columnas de Backlog, Pendientes, En curso y Finalizadas.' }}
            </p>
            <div class="mt-5 flex items-center justify-center gap-2">
                @if (trim($search) !== '' || $areaFiltro !== 'todas')
                    <flux:button variant="ghost" wire:click="$set('search', ''); $set('areaFiltro', 'todas')">
                        Limpiar filtros
                    </flux:button>
                @endif
                @can('create', \App\Models\KanbanBoard::class)
                    <flux:button variant="primary" icon="plus" wire:click="abrirModalCrear">
                        Crear Tablero
                    </flux:button>
                @endcan
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($this->boards as $board)
                @php
                    $total = (int) $board->total_cards_count;
                    $completadas = (int) $board->completed_cards_count;
                    $progreso = $total > 0 ? (int) round(($completadas / $total) * 100) : 0;
                    $puedeAdmin = $board->puedeAdministrar(auth()->user());
                @endphp
                <div
                    wire:key="board-card-{{ $board->id }}"
                    class="group relative flex flex-col justify-between rounded-xl border border-zinc-200 dark:border-zinc-700/80 bg-white dark:bg-zinc-900 p-5 transition-colors hover:border-zinc-300 dark:hover:border-zinc-600"
                >
                    <div class="space-y-3">
                        <!-- Top row: Área + menú -->
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="size-2.5 shrink-0 rounded-full {{ $this->colorDotClass($board->color) }}"></span>
                                <span class="text-xs font-medium text-zinc-500 dark:text-zinc-400 truncate">
                                    {{ $board->area }}
                                </span>
                                @if ($board->rol_acceso)
                                    <span class="inline-flex items-center gap-1 rounded-md bg-zinc-100 dark:bg-zinc-800 px-1.5 py-0.5 text-[11px] font-medium text-zinc-600 dark:text-zinc-300">
                                        <flux:icon name="shield-check" class="size-3" />
                                        {{ $board->rol_acceso }}
                                    </span>
                                @endif
                            </div>

                            @if ($puedeAdmin)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button size="xs" variant="ghost" icon="ellipsis-horizontal" aria-label="Opciones del tablero" />
                                    <flux:menu>
                                        <flux:menu.item icon="pencil-square" wire:click="abrirModalEditar({{ $board->id }})">
                                            Configurar tablero
                                        </flux:menu.item>
                                        <flux:menu.separator />
                                        <flux:menu.item icon="trash" variant="danger" wire:click="solicitarEliminar({{ $board->id }})">
                                            Eliminar tablero
                                        </flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </div>

                        <!-- Título y descripción -->
                        <a href="{{ route('tableros.show', $board) }}" wire:navigate class="block space-y-1.5 focus:outline-none">
                            <h2 class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100 group-hover:text-zinc-700 dark:group-hover:text-white transition-colors">
                                {{ $board->nombre }}
                            </h2>
                            @if ($board->descripcion)
                                <p class="line-clamp-2 text-sm text-zinc-500 dark:text-zinc-400 leading-relaxed">
                                    {{ $board->descripcion }}
                                </p>
                            @endif
                        </a>
                    </div>

                    <!-- Footer: Progreso + Miembros -->
                    <div class="mt-5 space-y-3 pt-4 border-t border-zinc-100 dark:border-zinc-800">
                        <div class="space-y-1.5">
                            <div class="flex items-center justify-between text-xs text-zinc-500 dark:text-zinc-400 tabular-nums">
                                <span>{{ $completadas }} de {{ $total }} finalizadas</span>
                                <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $progreso }}%</span>
                            </div>
                            <div class="h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div
                                    class="h-full rounded-full transition-all duration-300 {{ $this->colorDotClass($board->color) }}"
                                    style="width: {{ $progreso }}%"
                                ></div>
                            </div>
                        </div>

                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center -space-x-1.5">
                                @foreach ($board->members->take(4) as $member)
                                    <div
                                        title="{{ $member->nombreCompleto() ?: $member->email }}"
                                        class="flex size-6 items-center justify-center rounded-full bg-zinc-100 dark:bg-zinc-800 ring-2 ring-white dark:ring-zinc-900 text-[10px] font-semibold text-zinc-700 dark:text-zinc-200"
                                    >
                                        {{ $member->initials() }}
                                    </div>
                                @endforeach
                                @if ($board->members->count() > 4)
                                    <div class="flex size-6 items-center justify-center rounded-full bg-zinc-200 dark:bg-zinc-700 ring-2 ring-white dark:ring-zinc-900 text-[10px] font-semibold text-zinc-700 dark:text-zinc-200 tabular-nums">
                                        +{{ $board->members->count() - 4 }}
                                    </div>
                                @endif
                            </div>

                            <a
                                href="{{ route('tableros.show', $board) }}"
                                wire:navigate
                                class="inline-flex items-center gap-1 text-xs font-medium text-zinc-700 hover:text-zinc-950 dark:text-zinc-300 dark:hover:text-white transition-colors"
                            >
                                Abrir tablero
                                <flux:icon name="arrow-right" class="size-3.5" />
                            </a>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <!-- Modal Crear / Editar Tablero -->
    <flux:modal wire:model="showModalBoard" class="w-full max-w-xl max-h-[90vh] overflow-y-auto p-5 sm:p-6">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingBoardId ? 'Configurar Tablero' : 'Nuevo Tablero Kanban' }}</flux:heading>
                <flux:subheading>
                    {{ $editingBoardId
                        ? 'Actualiza los datos del tablero y quiénes pueden acceder.'
                        : 'Se creará automáticamente con las columnas Backlog, Pendientes, En curso y Finalizadas.' }}
                </flux:subheading>
            </div>

            <form wire:submit="guardarTablero" class="space-y-4">
                <flux:input
                    label="Nombre del tablero"
                    wire:model="nombre"
                    placeholder="ej. Proyectos TI 2026, Mejoras Infraestructura..."
                    required
                />

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:select label="Área" wire:model="area">
                        @foreach (KanbanBoard::AREAS as $areaOpt)
                            <option value="{{ $areaOpt }}">{{ $areaOpt }}</option>
                        @endforeach
                    </flux:select>

                    <div>
                        <flux:label>Color identificador</flux:label>
                        <div class="mt-2 flex items-center gap-2">
                            @foreach (KanbanBoard::COLORES as $colorKey => $colorLabel)
                                <button
                                    type="button"
                                    wire:click="$set('color', '{{ $colorKey }}')"
                                    title="{{ $colorLabel }}"
                                    aria-label="Color {{ $colorLabel }}"
                                    class="flex size-7 items-center justify-center rounded-full transition-transform cursor-pointer {{ $this->colorDotClass($colorKey) }} {{ $color === $colorKey ? 'ring-2 ring-offset-2 ring-zinc-900 dark:ring-white dark:ring-offset-zinc-900 scale-105' : 'opacity-70 hover:opacity-100' }}"
                                >
                                    @if ($color === $colorKey)
                                        <flux:icon name="check" class="size-3.5 text-white" />
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>

                <flux:textarea
                    label="Descripción (opcional)"
                    wire:model="descripcion"
                    placeholder="Objetivo o alcance de este tablero..."
                    rows="2"
                />

                <!-- Acceso y miembros -->
                <div class="space-y-3 rounded-xl border border-zinc-200 dark:border-zinc-700/80 bg-zinc-50/70 dark:bg-zinc-800/40 p-4">
                    <div class="space-y-0.5">
                        <div class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">Acceso y miembros</div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                            Administradores y Superadmin siempre tienen acceso. Puedes dar acceso por rol y/o invitar miembros puntuales.
                        </p>
                    </div>

                    <flux:select label="Rol con acceso automático (opcional)" wire:model="rol_acceso">
                        <option value="">Solo miembros invitados</option>
                        @foreach ($this->rolesDisponibles as $rolName)
                            <option value="{{ $rolName }}">{{ ucfirst(str_replace('_', ' ', $rolName)) }}</option>
                        @endforeach
                    </flux:select>

                    <div class="space-y-2">
                        <flux:label>Miembros del tablero ({{ count($miembrosSeleccionados) }})</flux:label>
                        <flux:input
                            wire:model.live.debounce.250ms="buscarMiembro"
                            placeholder="Filtrar funcionarios por nombre o correo..."
                            icon="magnifying-glass"
                            size="sm"
                        />
                        <div class="max-h-40 overflow-y-auto rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 divide-y divide-zinc-100 dark:divide-zinc-800 kanban-scroll">
                            @forelse ($this->usuariosDisponibles as $usuario)
                                <label class="flex items-center gap-2.5 px-3 py-2 text-xs hover:bg-zinc-50 dark:hover:bg-zinc-800/60 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        value="{{ $usuario->id }}"
                                        wire:model="miembrosSeleccionados"
                                        class="rounded border-zinc-300 dark:border-zinc-600 text-zinc-900 focus:ring-zinc-500"
                                    />
                                    <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-zinc-100 dark:bg-zinc-800 text-[10px] font-semibold text-zinc-700 dark:text-zinc-200">
                                        {{ $usuario->initials() }}
                                    </span>
                                    <span class="min-w-0 flex-1 truncate font-medium text-zinc-800 dark:text-zinc-200">
                                        {{ $usuario->nombreCompleto() ?: $usuario->email }}
                                    </span>
                                    <span class="hidden sm:inline text-[11px] text-zinc-400 truncate max-w-[160px]">
                                        {{ $usuario->email }}
                                    </span>
                                </label>
                            @empty
                                <div class="px-3 py-4 text-center text-xs text-zinc-500">
                                    No se encontraron funcionarios.
                                </div>
                            @endforelse
                        </div>
                    </div>
                </div>

                <div class="flex flex-col-reverse sm:flex-row items-center justify-end gap-2 pt-2">
                    <flux:button variant="ghost" class="w-full sm:w-auto" wire:click="$set('showModalBoard', false)">
                        Cancelar
                    </flux:button>
                    <flux:button variant="primary" type="submit" class="w-full sm:w-auto">
                        {{ $editingBoardId ? 'Guardar cambios' : 'Crear tablero' }}
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <!-- Modal Confirmación Eliminar Tablero -->
    <flux:modal wire:model="showModalEliminar" class="w-full max-w-md p-6">
        <div class="space-y-4">
            <div class="flex items-start gap-3">
                <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-600 dark:text-rose-400">
                    <flux:icon name="exclamation-triangle" class="size-5" />
                </div>
                <div>
                    <flux:heading size="lg">¿Eliminar tablero?</flux:heading>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        Se eliminará <strong>{{ $deletingBoardNombre }}</strong> junto con sus columnas y tarjetas. Esta acción se puede revertir solo desde administración.
                    </p>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-2">
                <flux:button variant="ghost" wire:click="$set('showModalEliminar', false)">
                    Cancelar
                </flux:button>
                <flux:button variant="danger" wire:click="confirmarEliminar">
                    Eliminar tablero
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
