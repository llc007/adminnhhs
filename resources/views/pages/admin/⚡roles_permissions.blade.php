<?php

use Livewire\Component;
use Livewire\Attributes\Title;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Flux\Flux;

new #[Title('Roles y Permisos')] class extends Component
{
    public ?int $selectedRoleId = null;
    public array $permisosSeleccionados = [];

    // Grouped standard permissions
    public array $groupedPermissions = [
        'Entrevistas' => [
            'ver-dashboard-entrevistas' => 'Ver Dashboard analítico y métricas globales',
            'ver-reportes-entrevistas' => 'Ver y exportar reportes estadísticos de entrevistas',
            'ver-entrevistas-propias' => 'Ver entrevistas asignadas a mí',
            'ver-entrevistas-general' => 'Ver todas las entrevistas del colegio',
            'ver-bitacoras' => 'Ver todas las bitácoras (detalles) de entrevistas',
            'crear-entrevistas' => 'Agendar y coordinar nuevas citas',
            'cancelar-entrevistas' => 'Cancelar entrevistas agendadas',
            'eliminar-entrevistas' => 'Eliminar o borrar registros de entrevistas',
            'ver-recepcion' => 'Ver panel de Recepción / Portería (sin permisos para registrar ingreso/salida)',
            'ingresar-apoderado' => 'Registrar ingreso/salida y anular ingresos en portería',
            'ver-entrevistas-confidenciales' => 'Ver y consultar entrevistas confidenciales / privadas (Equipo Psicosocial)',
            'crear-entrevistas-confidenciales' => 'Crear entrevistas confidenciales / privadas (Equipo Psicosocial)',
            'escribir-mensajes-agenda' => 'Escribir mensajes y publicar en la sección Anuncios de la Agenda',
        ],
        'Atrasos' => [
            'ingresar-atrasos' => 'Registrar atrasos de estudiantes en el módulo de Atrasos',
            'ver-atrasos' => 'Ver y consultar reportes e historial de atrasos (reportes futuros)',
            'ver-mis-atrasos' => 'Ver atrasos propios (para estudiantes en el futuro)',
        ],
        'Asistencia' => [
            'ver-asistencia' => 'Ver módulo de asistencia y alertas por baja asistencia',
            'justificar-asistencia' => 'Registrar y eliminar justificaciones de inasistencia',
            'importar-asistencia' => 'Importar reportes de asistencia desde Fullcollege y gestionar días no lectivos',
        ],
        'Estudiantes' => [
            'ver-estudiantes' => 'Ver lista e información de estudiantes',
            'editar-estudiantes' => 'Editar fichas de estudiantes',
            'importar-estudiantes' => 'Cargar estudiantes por CSV',
        ],
        'Adquisiciones' => [
            'crear-requerimientos' => 'Solicitar adquisiciones e insumos',
            'aprobar-requerimientos' => 'Aprobar o rechazar solicitudes de compras',
            'ver-requerimientos-general' => 'Ver historial general de adquisiciones',
        ],
        'Préstamos de Informática' => [
            'ver-prestamos-propios' => 'Ver mis equipos en comodato',
            'ver-prestamos-general' => 'Ver préstamos generales e inventario',
            'gestionar-prestamos' => 'Registrar préstamos, devoluciones e inventario',
        ],
        'Tableros' => [
            'ver-tableros' => 'Ver módulo de Tableros Kanban y acceder a tableros asignados',
            'crear-tableros' => 'Crear nuevos tableros Kanban',
        ],
        'Administración' => [
            'gestionar-modulos' => 'Habilitar/deshabilitar módulos y correos',
            'gestionar-funcionarios' => 'Administrar funcionarios (añadir, editar, asignar roles)',
            'gestionar-roles-permisos' => 'Gestionar roles y permisos del colegio',
            'restablecer-contrasenas' => 'Ver módulo Restablecer Contraseña e imprimir comprobantes de credenciales',
        ]
    ];

    public function mount(): void
    {
        // 1. Ensure all standard permissions exist in the database (global scope)
        foreach ($this->groupedPermissions as $category => $permissions) {
            foreach ($permissions as $name => $description) {
                Permission::findOrCreate($name, 'web');
            }
        }

        // 2. Load the first role of the current school by default
        $schoolId = auth()->user()->current_school_id;
        if ($schoolId) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

            // Pre-create standard roles if they do not exist
            $standardRoles = ['superadmin', 'administrador', 'directivo', 'docente', 'inspector', 'asistente', 'psicosocial', 'recepcion', 'solicitante_adquisiciones', 'ti', 'gerencia', 'rectoria', 'comision_ed'];
            foreach ($standardRoles as $roleName) {
                Role::findOrCreate($roleName, 'web');
            }

            $firstRole = Role::where('team_id', $schoolId)->orderBy('id', 'asc')->first();
            if ($firstRole) {
                $this->selectRole($firstRole->id);
            }
        }
    }

    public function selectRole(int $roleId): void
    {
        $schoolId = auth()->user()->current_school_id;
        app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

        $role = Role::where('team_id', $schoolId)->findOrFail($roleId);
        $this->selectedRoleId = $role->id;
        $this->permisosSeleccionados = $role->permissions->pluck('name')->toArray();
    }

    #[\Livewire\Attributes\Computed]
    public function roles()
    {
        $schoolId = auth()->user()->current_school_id;
        if (! $schoolId) {
            return collect();
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

        return Role::where('team_id', $schoolId)
            ->with('permissions')
            ->orderBy('id', 'asc')
            ->get();
    }

    #[\Livewire\Attributes\Computed]
    public function selectedRole()
    {
        if (! $this->selectedRoleId) {
            return null;
        }

        return Role::where('team_id', auth()->user()->current_school_id)
            ->find($this->selectedRoleId);
    }

    public function toggleCategory(string $category): void
    {
        if (! isset($this->groupedPermissions[$category])) {
            return;
        }

        $categoryPerms = array_keys($this->groupedPermissions[$category]);
        $allSelected = empty(array_diff($categoryPerms, $this->permisosSeleccionados));

        if ($allSelected) {
            $this->permisosSeleccionados = array_values(array_diff($this->permisosSeleccionados, $categoryPerms));
        } else {
            $this->permisosSeleccionados = array_values(array_unique(array_merge($this->permisosSeleccionados, $categoryPerms)));
        }
    }

    public function guardar(): void
    {
        $schoolId = auth()->user()->current_school_id;
        if (! $schoolId || ! $this->selectedRoleId) {
            return;
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);
        $role = Role::where('team_id', $schoolId)->findOrFail($this->selectedRoleId);

        $role->syncPermissions($this->permisosSeleccionados);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Flux::toast(
            heading: __('Permisos Guardados'),
            text: __('Los permisos para el rol ":role" han sido actualizados con éxito.', ['role' => strtoupper($role->name)]),
            variant: 'success'
        );
    }
}; ?>

<div class="max-w-7xl mx-auto w-full pb-8 space-y-5">
    <x-header
        :titulo="__('Roles y Permisos')"
        :subtitulo="__('Asigna y gestiona las facultades específicas de cada perfil de funcionario en el establecimiento.')"
        icono="shield-check"
    />

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        {{-- Columna Izquierda: Listado de Roles --}}
        <div class="lg:col-span-3 lg:sticky lg:top-6">
            <flux:card size="sm" class="p-3">
                <div class="px-2 pb-2 mb-1.5 border-b border-zinc-100 dark:border-zinc-800 flex items-center justify-between">
                    <span class="text-[11px] font-bold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                        {{ __('Roles disponibles') }}
                    </span>
                    <span class="text-[11px] text-zinc-400">{{ $this->roles->count() }}</span>
                </div>
                <div class="space-y-0.5">
                    @foreach ($this->roles as $role)
                        @php $isActive = $this->selectedRoleId === $role->id; @endphp
                        <button type="button" wire:click="selectRole({{ $role->id }})"
                            class="w-full text-left flex items-center justify-between gap-2 px-2.5 py-1.5 rounded-md text-xs transition-colors cursor-pointer {{ $isActive ? 'bg-[#00376e]/10 dark:bg-blue-500/20 text-[#00376e] dark:text-blue-300 font-semibold' : 'text-zinc-600 dark:text-zinc-400 hover:bg-zinc-100/70 dark:hover:bg-zinc-800/60 font-medium' }}">
                            <span class="capitalize truncate">{{ str_replace('_', ' ', $role->name) }}</span>
                            <span class="shrink-0 px-1.5 py-0.5 rounded text-[10px] font-semibold tabular-nums {{ $isActive ? 'bg-[#00376e] text-white dark:bg-blue-500 dark:text-zinc-950' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400' }}">
                                {{ $role->permissions->count() }}
                            </span>
                        </button>
                    @endforeach
                </div>
            </flux:card>
        </div>

        {{-- Columna Derecha: Matriz de Permisos --}}
        <div class="lg:col-span-9">
            @if ($this->selectedRole)
                @php
                    $totalPermissions = collect($groupedPermissions)->flatten()->count();
                @endphp
                <form wire:submit="guardar">
                    <flux:card size="sm" class="p-5">
                        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 dark:border-zinc-700 pb-3.5 mb-5">
                            <div class="flex items-center gap-2.5">
                                <flux:heading size="base" class="capitalize font-bold">
                                    {{ str_replace('_', ' ', $this->selectedRole->name) }}
                                </flux:heading>
                                <flux:badge size="sm" color="blue">
                                    {{ count($permisosSeleccionados) }} / {{ $totalPermissions }} {{ __('activos') }}
                                </flux:badge>
                            </div>
                            <flux:button type="submit" size="sm" variant="primary" icon="check" class="cursor-pointer">
                                {{ __('Guardar Permisos') }}
                            </flux:button>
                        </div>

                        <div class="space-y-5">
                            @foreach ($groupedPermissions as $category => $permissions)
                                @php
                                    $categoryKeys = array_keys($permissions);
                                    $selectedInCategory = count(array_intersect($categoryKeys, $permisosSeleccionados));
                                    $allCategorySelected = $selectedInCategory === count($categoryKeys);
                                @endphp
                                <div class="space-y-2">
                                    <div class="flex items-center justify-between border-b border-zinc-100 dark:border-zinc-800 pb-1">
                                        <div class="flex items-center gap-2">
                                            <h4 class="text-[11px] font-bold uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                                                {{ $category }}
                                            </h4>
                                            <span class="text-[10px] font-medium text-zinc-400 tabular-nums">
                                                ({{ $selectedInCategory }}/{{ count($categoryKeys) }})
                                            </span>
                                        </div>
                                        <button type="button" wire:click="toggleCategory('{{ $category }}')"
                                            class="text-[11px] font-medium text-[#00376e] dark:text-blue-400 hover:underline cursor-pointer">
                                            {{ $allCategorySelected ? __('Quitar todos') : __('Marcar todos') }}
                                        </button>
                                    </div>

                                    <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                                        @foreach ($permissions as $name => $description)
                                            <div class="px-2.5 py-2 rounded-lg border border-zinc-200/80 dark:border-zinc-700/70 hover:bg-zinc-50 dark:hover:bg-zinc-800/50 has-[[data-checked]]:bg-blue-50/50 has-[[data-checked]]:border-blue-200 dark:has-[[data-checked]]:bg-blue-950/30 dark:has-[[data-checked]]:border-blue-800/60 transition-colors">
                                                <flux:field variant="inline" class="!gap-x-2.5 !gap-y-0.5">
                                                    <flux:checkbox wire:model="permisosSeleccionados" value="{{ $name }}" />
                                                    <flux:label class="text-xs font-semibold text-zinc-800 dark:text-zinc-200 cursor-pointer leading-snug">
                                                        {{ $name }}
                                                    </flux:label>
                                                    <flux:description class="text-[11px] text-zinc-500 dark:text-zinc-400 leading-tight">
                                                        {{ $description }}
                                                    </flux:description>
                                                </flux:field>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </flux:card>
                </form>
            @else
                <flux:card class="flex flex-col items-center justify-center py-10 text-center text-zinc-400">
                    <flux:icon.shield-check class="size-10 mb-2 text-zinc-300" />
                    <p class="text-sm">{{ __('Selecciona un rol en el panel de la izquierda para gestionar sus permisos.') }}</p>
                </flux:card>
            @endif
        </div>
    </div>
</div>
