<?php

use App\Models\User;
use App\Services\FirmaDocenteService;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Firmas Electrónicas')] class extends Component
{
    use WithPagination;

    public string $search = '';

    public string $filtroEstado = 'todos'; // 'todos', 'firmados', 'pendientes'

    public string $filtroRol = 'todos'; // 'todos', 'docente', 'directivo'

    public bool $moduloHabilitado = false;

    public string $visibleHasta = '';

    public function mount(): void
    {
        if (! Auth::user()?->hasRole(['directivo', 'administrador', 'superadmin'])) {
            abort(403, 'No tienes permiso para acceder a esta página.');
        }

        $school = Auth::user()->currentSchool;

        if ($school) {
            $this->moduloHabilitado = filter_var($school->modulos_publicados['firma_docentes_habilitada'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $this->visibleHasta = $school->firmaDocentesHasta() ?? '';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFiltroEstado(): void
    {
        $this->resetPage();
    }

    public function updatedFiltroRol(): void
    {
        $this->resetPage();
    }

    /**
     * Return an inline base64 data URI for the user's signature to avoid
     * firing dozens of concurrent authenticated HTTP requests per page load.
     */
    public function firmaPreviewUri(User $usuario): ?string
    {
        if (! filled($usuario->firma_path) || ! Storage::disk('local')->exists($usuario->firma_path)) {
            return null;
        }

        $bytes = Storage::disk('local')->get($usuario->firma_path);

        if ($bytes === null || $bytes === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($bytes);
    }

    #[Computed]
    public function puedeAdministrar(): bool
    {
        return (bool) Auth::user()?->hasRole(['administrador', 'superadmin']);
    }

    public function guardarConfiguracion(): void
    {
        if (! $this->puedeAdministrar) {
            abort(403);
        }

        $this->validate([
            'visibleHasta' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'visibleHasta.date_format' => 'La fecha límite debe tener un formato válido.',
        ]);

        $school = Auth::user()->currentSchool;

        if (! $school) {
            Flux::toast(
                heading: 'Error',
                text: 'No tienes un colegio activo seleccionado.',
                variant: 'danger'
            );

            return;
        }

        $school->actualizarConfigFirmaDocentes($this->moduloHabilitado, $this->visibleHasta ?: null);
        unset($this->moduloActivoActualmente);

        Flux::toast(
            heading: 'Configuración actualizada',
            text: $school->firmaDocentesHabilitada()
                ? 'El módulo "Mi Firma" está ACTIVO para docentes y directivos.'
                : 'El módulo "Mi Firma" quedó desactivado para docentes y directivos.',
            variant: $school->firmaDocentesHabilitada() ? 'success' : 'warning'
        );
    }

    public function eliminarFirma(int $userId, FirmaDocenteService $service): void
    {
        if (! $this->puedeAdministrar) {
            abort(403);
        }

        $schoolId = Auth::user()->current_school_id;

        $usuario = User::query()
            ->where('id', $userId)
            ->whereHas('schools', fn ($q) => $q->where('schools.id', $schoolId))
            ->first();

        if (! $usuario) {
            return;
        }

        $service->eliminar($usuario);
        unset($this->todosDocentes, $this->docentes, $this->estadisticas);

        Flux::toast(
            heading: 'Firma eliminada',
            text: "Se eliminó la firma de {$usuario->nombreCompleto()}.",
            variant: 'success'
        );
    }

    #[Computed]
    public function schoolId(): ?int
    {
        return Auth::user()?->current_school_id;
    }

    #[Computed]
    public function moduloActivoActualmente(): bool
    {
        $school = Auth::user()?->currentSchool;

        return $school ? $school->firmaDocentesHabilitada() : false;
    }

    #[Computed]
    public function todosDocentes()
    {
        if (! $this->schoolId) {
            return collect();
        }

        return User::query()
            ->whereHas('schools', fn ($q) => $q->where('schools.id', $this->schoolId))
            ->whereHas('roles', fn ($q) => $q->where('roles.team_id', $this->schoolId)->whereIn('roles.name', ['docente', 'directivo']))
            ->with(['roles' => fn ($q) => $q->where('roles.team_id', $this->schoolId)->whereIn('roles.name', ['docente', 'directivo'])])
            ->orderBy('apellido_pat')
            ->orderBy('apellido_mat')
            ->orderBy('nombres')
            ->get();
    }

    #[Computed]
    public function estadisticas(): array
    {
        $todos = $this->todosDocentes;
        $total = $todos->count();
        $firmados = $todos->filter(fn (User $u) => $u->tieneFirma())->count();
        $pendientes = $total - $firmados;
        $porcentaje = $total > 0 ? (int) round(($firmados / $total) * 100) : 0;

        return [
            'total' => $total,
            'firmados' => $firmados,
            'pendientes' => $pendientes,
            'porcentaje' => $porcentaje,
        ];
    }

    #[Computed]
    public function docentes(): LengthAwarePaginator
    {
        $search = mb_strtolower(trim($this->search), 'UTF-8');

        $filtered = $this->todosDocentes
            ->filter(function (User $usuario) use ($search) {
                $tieneFirma = $usuario->tieneFirma();

                if ($this->filtroEstado === 'firmados' && ! $tieneFirma) {
                    return false;
                }

                if ($this->filtroEstado === 'pendientes' && $tieneFirma) {
                    return false;
                }

                if ($this->filtroRol !== 'todos') {
                    $roleNames = $usuario->roles->pluck('name')->all();

                    if (! in_array($this->filtroRol, $roleNames, true)) {
                        return false;
                    }
                }

                if ($search === '') {
                    return true;
                }

                $haystack = mb_strtolower(implode(' ', array_filter([
                    $usuario->nombreCompleto(),
                    $usuario->email,
                    $usuario->rutCompleto(),
                    $usuario->rut_numero,
                ])), 'UTF-8');

                return str_contains($haystack, $search);
            })
            ->values();

        $perPage = 25;
        $page = $this->getPage();

        return new LengthAwarePaginator(
            $filtered->forPage($page, $perPage)->values(),
            $filtered->count(),
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
    }
}; ?>

<div class="max-w-7xl mx-auto w-full pb-12 space-y-6">
    <x-header
        :titulo="__('Firmas Electrónicas')"
        :subtitulo="__('Visualiza y descarga las firmas de docentes y directivos en PNG sin fondo (500×400 px).')"
        icono="pencil-square"
    />

    {{-- Control de visibilidad temporal (solo Administrador y Superadmin) --}}
    @if ($this->puedeAdministrar)
        <form wire:submit="guardarConfiguracion" class="rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 p-6 shadow-sm space-y-4">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div class="space-y-1">
                    <div class="flex items-center gap-2.5">
                        <h3 class="text-base font-bold text-zinc-900 dark:text-zinc-100">
                            Visibilidad para Docentes y Directivos
                        </h3>
                        @if ($this->moduloActivoActualmente)
                            <flux:badge color="emerald" size="sm">Activo</flux:badge>
                        @else
                            <flux:badge color="zinc" size="sm">Desactivado</flux:badge>
                        @endif
                    </div>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        Actívalo solo durante los días de recolección. Al desactivarlo, se oculta "Mi Firma", pero las firmas ya registradas siguen disponibles para descarga aquí.
                    </p>
                </div>

                <div class="flex flex-wrap items-end gap-3">
                    <div class="flex items-center gap-2.5 rounded-xl border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800/60 px-3.5 py-2">
                        <flux:switch wire:model.live="moduloHabilitado" />
                        <span class="text-xs font-semibold text-zinc-700 dark:text-zinc-200">
                            {{ $moduloHabilitado ? 'Habilitado' : 'Deshabilitado' }}
                        </span>
                    </div>

                    <div class="w-44">
                        <flux:input
                            type="date"
                            wire:model="visibleHasta"
                            :label="__('Visible hasta (opcional)')"
                            size="sm"
                        />
                    </div>

                    <flux:button type="submit" variant="primary" size="sm" class="bg-[#00376e] hover:bg-blue-800 text-white">
                        Guardar
                    </flux:button>
                </div>
            </div>
            <flux:error name="visibleHasta" />
        </form>
    @endif

    {{-- KPIs --}}
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">Total Docentes y Directivos</p>
            <p class="mt-2 text-3xl font-extrabold text-zinc-900 dark:text-zinc-100">{{ $this->estadisticas['total'] }}</p>
        </div>
        <div class="rounded-2xl border border-emerald-200/80 dark:border-emerald-800/50 bg-emerald-50/40 dark:bg-emerald-950/20 p-5 shadow-sm">
            <div class="flex items-center justify-between">
                <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">Con Firma</p>
                <span class="text-xs font-bold text-emerald-700 dark:text-emerald-300">{{ $this->estadisticas['porcentaje'] }}%</span>
            </div>
            <p class="mt-2 text-3xl font-extrabold text-emerald-800 dark:text-emerald-300">{{ $this->estadisticas['firmados'] }}</p>
        </div>
        <div class="rounded-2xl border border-amber-200/80 dark:border-amber-800/50 bg-amber-50/40 dark:bg-amber-950/20 p-5 shadow-sm">
            <p class="text-xs font-bold uppercase tracking-wider text-amber-700 dark:text-amber-400">Pendientes</p>
            <p class="mt-2 text-3xl font-extrabold text-amber-800 dark:text-amber-300">{{ $this->estadisticas['pendientes'] }}</p>
        </div>
    </div>

    {{-- Filtros y descarga masiva --}}
    <div class="rounded-2xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 shadow-sm overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-zinc-100 dark:border-zinc-800 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-3 flex-1">
                <div class="w-full sm:max-w-xs">
                    <flux:input
                        wire:model.live.debounce.250ms="search"
                        icon="magnifying-glass"
                        placeholder="Buscar por nombre, RUT o correo..."
                        clearable
                    />
                </div>

                <div class="flex items-center gap-1 rounded-xl bg-zinc-100 dark:bg-zinc-800 p-1 self-start">
                    <button
                        type="button"
                        wire:click="$set('filtroEstado', 'todos')"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer {{ $filtroEstado === 'todos' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-zinc-100 shadow-xs' : 'text-zinc-600 dark:text-zinc-400' }}"
                    >
                        Todos ({{ $this->estadisticas['total'] }})
                    </button>
                    <button
                        type="button"
                        wire:click="$set('filtroEstado', 'firmados')"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer {{ $filtroEstado === 'firmados' ? 'bg-white dark:bg-zinc-700 text-emerald-700 dark:text-emerald-300 shadow-xs' : 'text-zinc-600 dark:text-zinc-400' }}"
                    >
                        Con firma ({{ $this->estadisticas['firmados'] }})
                    </button>
                    <button
                        type="button"
                        wire:click="$set('filtroEstado', 'pendientes')"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer {{ $filtroEstado === 'pendientes' ? 'bg-white dark:bg-zinc-700 text-amber-700 dark:text-amber-300 shadow-xs' : 'text-zinc-600 dark:text-zinc-400' }}"
                    >
                        Pendientes ({{ $this->estadisticas['pendientes'] }})
                    </button>
                </div>

                <div class="flex items-center gap-1 rounded-xl bg-zinc-100 dark:bg-zinc-800 p-1 self-start">
                    <button
                        type="button"
                        wire:click="$set('filtroRol', 'todos')"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer {{ $filtroRol === 'todos' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-zinc-100 shadow-xs' : 'text-zinc-600 dark:text-zinc-400' }}"
                    >
                        Todos los roles
                    </button>
                    <button
                        type="button"
                        wire:click="$set('filtroRol', 'docente')"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer {{ $filtroRol === 'docente' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-zinc-100 shadow-xs' : 'text-zinc-600 dark:text-zinc-400' }}"
                    >
                        Docentes
                    </button>
                    <button
                        type="button"
                        wire:click="$set('filtroRol', 'directivo')"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer {{ $filtroRol === 'directivo' ? 'bg-white dark:bg-zinc-700 text-zinc-900 dark:text-zinc-100 shadow-xs' : 'text-zinc-600 dark:text-zinc-400' }}"
                    >
                        Directivos
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-2">
                @if ($this->estadisticas['firmados'] > 0)
                    <flux:button
                        :href="route('admin.firmas_docentes.descargar_zip')"
                        variant="primary"
                        size="sm"
                        icon="arrow-down-tray"
                        class="bg-[#00376e] hover:bg-blue-800 text-white"
                    >
                        Descargar Todas (.ZIP)
                    </flux:button>
                @else
                    <flux:button size="sm" icon="arrow-down-tray" disabled>
                        Descargar Todas (.ZIP)
                    </flux:button>
                @endif
            </div>
        </div>

        {{-- Tabla de docentes y directivos --}}
        @if ($this->docentes->isEmpty())
            <div class="p-12 text-center text-sm text-zinc-500 dark:text-zinc-400">
                No se encontraron docentes ni directivos con los filtros seleccionados.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-zinc-100 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-950/40 text-[11px] font-bold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                            <th class="py-3 px-4">Nombre</th>
                            <th class="py-3 px-4">Rol</th>
                            <th class="py-3 px-4">Estado</th>
                            <th class="py-3 px-4">Vista Previa</th>
                            <th class="py-3 px-4">Última Actualización</th>
                            <th class="py-3 px-4 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800 text-sm">
                        @foreach ($this->docentes as $usuario)
                            @php($previewUri = $this->firmaPreviewUri($usuario))
                            @php($tieneFirma = $previewUri !== null)
                            @php($rolesUsuario = $usuario->roles->pluck('name')->all())
                            <tr wire:key="usuario-firma-{{ $usuario->id }}" class="hover:bg-zinc-50/60 dark:hover:bg-zinc-800/30 transition">
                                <td class="py-3.5 px-4">
                                    <div class="font-semibold text-zinc-900 dark:text-zinc-100">
                                        {{ $usuario->nombreCompleto() }}
                                    </div>
                                    <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $usuario->email }}
                                        @if ($usuario->rutCompleto())
                                            · {{ $usuario->rutCompleto() }}
                                        @endif
                                    </div>
                                </td>
                                <td class="py-3.5 px-4">
                                    <div class="flex flex-wrap gap-1">
                                        @if (in_array('directivo', $rolesUsuario, true))
                                            <flux:badge color="blue" size="sm">Directivo</flux:badge>
                                        @endif
                                        @if (in_array('docente', $rolesUsuario, true))
                                            <flux:badge color="zinc" size="sm">Docente</flux:badge>
                                        @endif
                                    </div>
                                </td>
                                <td class="py-3.5 px-4">
                                    @if ($tieneFirma)
                                        <flux:badge color="emerald" size="sm">Registrada</flux:badge>
                                    @else
                                        <flux:badge color="amber" size="sm">Pendiente</flux:badge>
                                    @endif
                                </td>
                                <td class="py-3.5 px-4">
                                    @if ($tieneFirma)
                                        <div
                                            class="w-20 h-16 rounded-lg border border-zinc-200 dark:border-zinc-700 p-1 flex items-center justify-center overflow-hidden"
                                            style="background-image: linear-gradient(45deg, #f4f4f5 25%, transparent 25%), linear-gradient(-45deg, #f4f4f5 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #f4f4f5 75%), linear-gradient(-45deg, transparent 75%, #f4f4f5 75%); background-size: 10px 10px; background-position: 0 0, 0 5px, 5px -5px, -5px 0px; background-color: #ffffff;"
                                        >
                                            <img
                                                src="{{ $previewUri }}"
                                                alt="Firma de {{ $usuario->nombreCompleto() }}"
                                                class="w-full h-full object-contain"
                                            >
                                        </div>
                                    @else
                                        <span class="text-xs text-zinc-400 italic">Sin firma</span>
                                    @endif
                                </td>
                                <td class="py-3.5 px-4 text-xs text-zinc-600 dark:text-zinc-400">
                                    @if ($tieneFirma && $usuario->firma_actualizada_at)
                                        {{ $usuario->firma_actualizada_at->setTimezone('America/Santiago')->format('d/m/Y H:i') }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="py-3.5 px-4 text-right">
                                    @if ($tieneFirma)
                                        <div class="inline-flex items-center gap-1.5">
                                            <flux:button
                                                :href="route('admin.firmas_docentes.descargar', ['user' => $usuario->id])"
                                                size="sm"
                                                variant="outline"
                                                icon="arrow-down-tray"
                                            >
                                                PNG
                                            </flux:button>
                                            @if ($this->puedeAdministrar)
                                                <flux:button
                                                    wire:click="eliminarFirma({{ $usuario->id }})"
                                                    wire:confirm="¿Seguro que deseas eliminar la firma de {{ $usuario->nombreCompleto() }}? Deberá volver a firmarla."
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="trash"
                                                    class="text-red-600 hover:text-red-700"
                                                />
                                            @endif
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($this->docentes->hasPages())
                <div class="p-4 border-t border-zinc-100 dark:border-zinc-800">
                    <flux:pagination :paginator="$this->docentes" />
                </div>
            @endif
        @endif
    </div>
</div>
