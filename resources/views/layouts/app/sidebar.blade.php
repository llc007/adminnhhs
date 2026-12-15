@php
    $user = auth()->user();
    $school = $user?->currentSchool;
    $modulos = is_array($school?->modulos_publicados) ? $school->modulos_publicados : [];
    $modulosEntrevistas = $modulos['entrevistas'] ?? true;
    $modulosEstudiantes = $modulos['estudiantes'] ?? true;
    $modulosAtrasos = $modulos['atrasos'] ?? true;
    $modulosAsistencia = $modulos['asistencia'] ?? true;
    $modulosAdquisiciones = $modulos['adquisiciones'] ?? true;
    $modulosPrestamos = $modulos['prestamos'] ?? true;
    $modulosFirmaDocentes = $school ? $school->firmaDocentesHabilitada() : false;
    $isAdmin = $user ? $user->hasRole(['administrador', 'directivo', 'superadmin']) : false;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    @include('partials.head')
</head>

<body class="min-h-screen bg-white dark:bg-zinc-800">
    <flux:sidebar sticky collapsible class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:sidebar.header>
            <x-app-logo :sidebar="true" :href="$user
                ? ($user->hasRole(['superadmin', 'administrador', 'directivo']) ||
                $user->can('ver-dashboard-entrevistas')
                    ? route('dashboard')
                    : ($user->hasRole(['gerencia', 'rectoria'])
                        ? route('direccion.dashboard')
                        : ($user->hasRole('estudiante')
                            ? route('portal-apoderado')
                            : ($user->can('ver-entrevistas-propias')
                                ? route('entrevistas.agenda')
                                : route('entrevistas.index')))))
                : route('login')" wire:navigate />
            <flux:sidebar.collapse
                class="in-data-flux-sidebar-on-desktop:not-in-data-flux-sidebar-collapsed-desktop:-mr-2" />
        </flux:sidebar.header>

        <livewire:admin.seleccionar-colegio />

        <flux:sidebar.nav>
            @if (auth()->user()->hasRole('estudiante'))
                <flux:sidebar.group class="grid mb-2" :heading="__('Portal Familia')">
                    <flux:sidebar.item icon="academic-cap" :href="route('portal-apoderado')"
                        :current="request()->routeIs('portal-apoderado')" wire:navigate>
                        {{ __('Portal Apoderado') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif
            @if (auth()->user()->hasRole(['docente', 'directivo']) && $modulosFirmaDocentes)
                <flux:sidebar.group class="grid mb-2" :heading="__('Firma Electrónica')">
                    <flux:sidebar.item icon="pencil-square" :href="route('docentes.mi_firma')"
                        :current="request()->routeIs('docentes.mi_firma')" wire:navigate>
                        {{ __('Mi Firma') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif
            @if (auth()->user()->hasRole(['superadmin', 'administrador', 'directivo', 'gerencia', 'rectoria']) ||
                    auth()->user()->can('ver-dashboard-gerencia'))
                <flux:sidebar.group class="grid mb-2" :heading="__('Direccion & Rectoria')">
                    <flux:sidebar.item icon="presentation-chart-line" :href="route('direccion.dashboard')"
                        :current="request()->routeIs('direccion.dashboard') || request()->routeIs('gerencia.dashboard')" wire:navigate>
                        {{ __('Reporte Entrevistas') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif

            @if (
                (auth()->user()->hasRole(['superadmin', 'estudiante']) ||
                    auth()->user()->canAny([
                            'ver-entrevistas-propias',
                            'ver-entrevistas-general',
                            'crear-entrevistas',
                            'cancelar-entrevistas',
                            'ingresar-apoderado',
                            'ver-recepcion',
                        ])) &&
                    ($isAdmin || $modulosEntrevistas))
                <flux:sidebar.group :heading="__('Entrevistas')" class="grid">
                    @if (auth()->user()->hasRole(['superadmin', 'administrador', 'directivo']) || auth()->user()->can('ver-dashboard-entrevistas'))
                        <flux:sidebar.item icon="home" :href="route('dashboard')"
                            :current="request()->routeIs('dashboard')" wire:navigate>
                            {{ 'Dashboard' }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->hasRole(['superadmin', 'administrador', 'directivo', 'gerencia', 'rectoria']) ||
                            auth()->user()->can('ver-reportes-entrevistas'))
                        <flux:sidebar.item icon="chart-bar" :href="route('reportes.index')"
                            :current="request()->routeIs('reportes.index')" wire:navigate>
                            {{ __('Reportes') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->canAny(['ingresar-apoderado', 'ver-recepcion']) || auth()->user()->hasRole('superadmin'))
                        <flux:sidebar.item icon="building-office-2" :href="route('entrevistas.recepcion')"
                            :current="request()->routeIs('entrevistas.recepcion')" wire:navigate>
                            {{ __('Recepción / Portería') }}
                        </flux:sidebar.item>
                    @endif

                    @if (
                        (auth()->user()->hasRole('superadmin') || auth()->user()->can('ver-entrevistas-propias')) &&
                            ($isAdmin || $modulosEntrevistas))
                        <flux:sidebar.item icon="calendar-days" :href="route('entrevistas.agenda')"
                            :current="request()->routeIs('entrevistas.agenda')" wire:navigate>
                            {{ __('Mi Agenda') }}
                        </flux:sidebar.item>
                    @endif

                    @if (
                        (auth()->user()->hasRole(['superadmin', 'estudiante']) ||
                            auth()->user()->canAny(['ver-entrevistas-propias', 'ver-entrevistas-general'])) &&
                            ($isAdmin || $modulosEntrevistas))
                        <flux:sidebar.item icon="table-cells" :href="route('entrevistas.index')"
                            :current="request()->routeIs('entrevistas.index')" wire:navigate>
                            {{ auth()->user()->hasRole('estudiante') ? __('Mi Historial') : __('Historial General') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
            @endif

            @if (
                (auth()->user()->hasRole('superadmin') ||
                    auth()->user()->canAny(['ver-estudiantes', 'gestionar-funcionarios', 'restablecer-contrasenas'])) &&
                    ($isAdmin || $modulosEstudiantes))
                <flux:sidebar.group :heading="__('Gestión Académica')" class="grid mt-4">
                    @if (
                        (auth()->user()->hasRole('superadmin') || auth()->user()->can('ver-estudiantes')) &&
                            ($isAdmin || $modulosEstudiantes))
                        <flux:sidebar.item icon="users" :href="route('estudiantes.index')"
                            :current="request()->routeIs('estudiantes.index') || request()->routeIs('estudiantes.ficha')"
                            wire:navigate>
                            {{ __('Estudiantes') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->hasRole('superadmin') || auth()->user()->can('gestionar-funcionarios'))
                        <flux:sidebar.item icon="briefcase" :href="route('funcionarios.index')"
                            :current="request()->routeIs('funcionarios.index') || request()->routeIs('funcionarios.ficha') || request()->routeIs('funcionarios.carga_masiva')"
                            wire:navigate>
                            {{ __('Funcionarios') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->hasRole(['superadmin', 'administrador', 'directivo']) || auth()->user()->can('gestionar-funcionarios'))
                        <flux:sidebar.item icon="academic-cap" :href="route('docentes.index')"
                            :current="request()->routeIs('docentes.*')"
                            wire:navigate>
                            {{ __('Docentes') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->hasRole('superadmin') || auth()->user()->can('restablecer-contrasenas'))
                        <flux:sidebar.item icon="key" :href="route('usuarios.restablecer_clave')"
                            :current="request()->routeIs('usuarios.restablecer_clave')"
                            wire:navigate>
                            {{ __('Restablecer Contraseña') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
            @endif

            @if (
                (auth()->user()->hasRole('superadmin') ||
                    auth()->user()->canAny(['ingresar-atrasos', 'ver-atrasos', 'ver-mis-atrasos'])) &&
                    ($isAdmin || $modulosAtrasos))
                <flux:sidebar.group :heading="__('Atrasos')" class="grid mt-4">
                    @if (
                        (auth()->user()->hasRole('superadmin') ||
                            auth()->user()->can('ingresar-atrasos')) &&
                            ($isAdmin || $modulosAtrasos))
                        <flux:sidebar.item icon="clock" :href="route('atrasos.index')"
                            :current="request()->routeIs('atrasos.index')" wire:navigate>
                            {{ __('Registrar Atrasos') }}
                        </flux:sidebar.item>
                    @endif
                    @if (
                        (auth()->user()->hasRole('superadmin') ||
                            auth()->user()->canAny(['ver-atrasos', 'ingresar-atrasos'])) &&
                            ($isAdmin || $modulosAtrasos))
                        <flux:sidebar.item icon="table-cells" :href="route('atrasos.historial')"
                            :current="request()->routeIs('atrasos.historial')" wire:navigate>
                            {{ __('Historial General') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
            @endif

            @if (
                (auth()->user()->hasRole(['superadmin', 'administrador', 'directivo', 'inspector']) ||
                    auth()->user()->canAny(['ver-asistencia', 'justificar-asistencia', 'importar-asistencia'])) &&
                    ($isAdmin || $modulosAsistencia))
                <flux:sidebar.group :heading="__('Asistencia')" class="grid mt-4">
                    <flux:sidebar.item icon="clipboard-document-list" :href="route('asistencia.index')"
                        :current="request()->routeIs('asistencia.*')" wire:navigate>
                        {{ __('Asistencia y Alertas') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif

            @if (auth()->user()->hasRole(['comision_ed', 'superadmin']))
                <flux:sidebar.group :heading="__('Evaluación Docente')" class="grid mt-4">
                    <flux:sidebar.item icon="chart-bar-square" :href="route('encuestas.resultados')"
                        :current="request()->routeIs('encuestas.resultados')" wire:navigate>
                        {{ __('Resultados Docentes') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="building-library" :href="route('encuestas.directivos.resultados')"
                        :current="request()->routeIs('encuestas.directivos.resultados')" wire:navigate>
                        {{ __('Resultados Directivos') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="qr-code" :href="route('encuestas.imprimir_qr')"
                        :current="request()->routeIs('encuestas.imprimir_qr')">
                        {{ __('Imprimir QR y PINs') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="computer-desktop" :href="route('encuestas.kiosco')"
                        :current="request()->routeIs('encuestas.kiosco')">
                        {{ __('Encuesta Docentes (QR)') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="clipboard-document-check" :href="route('encuestas.directivos.kiosco')"
                        :current="request()->routeIs('encuestas.directivos.kiosco')">
                        {{ __('Encuesta Directivos (QR)') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif

            @if (auth()->user()->hasRole(['administrador', 'superadmin', 'directivo']))
                <flux:sidebar.group :heading="__('Administración')" class="grid mt-4">
                    @if (auth()->user()->hasRole(['administrador', 'superadmin']))
                        <flux:sidebar.item icon="arrow-path-rounded-square"
                            :href="route('estudiantes.sincronizar_correos')"
                            :current="request()->routeIs('estudiantes.sincronizar_correos')" wire:navigate>
                            {{ __('Sincronizar Correos') }}
                        </flux:sidebar.item>
                    @endif
                    <flux:sidebar.item icon="pencil-square"
                        :href="route('admin.firmas_docentes')"
                        :current="request()->routeIs('admin.firmas_docentes')" wire:navigate>
                        {{ __('Firmas Electrónicas') }}
                    </flux:sidebar.item>
                    @if (auth()->user()->hasRole('superadmin'))
                        <flux:sidebar.item icon="adjustments-horizontal" :href="route('admin.modules')"
                            :current="request()->routeIs('admin.modules')" wire:navigate>
                            {{ __('Módulos') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="clock" :href="route('funcionarios.calculadora_horas')"
                            :current="request()->routeIs('funcionarios.calculadora_horas')" wire:navigate>
                            {{ __('Calculadora 42 Hrs') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="envelope" :href="route('admin.mail_logs')"
                            :current="request()->routeIs('admin.mail_logs')" wire:navigate>
                            {{ __('Historial de Correos') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="key" :href="route('admin.roles_permissions')"
                            :current="request()->routeIs('admin.roles_permissions')" wire:navigate>
                            {{ __('Roles y Permisos') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
            @endif


            @php
                $canSeeAdquisicionesGroup =
                    auth()
                        ->user()
                        ->hasRole(['solicitante_adquisiciones', 'administrador', 'superadmin', 'ti']) ||
                    auth()
                        ->user()
                        ->canAny(['crear-requerimientos', 'aprobar-requerimientos', 'ver-requerimientos-general']);
            @endphp
            @if ($canSeeAdquisicionesGroup && ($isAdmin || $modulosAdquisiciones))
                <flux:sidebar.group :heading="__('Adquisiciones e Inventario')" class="grid mt-4">
                    @if (auth()->user()->hasRole(['solicitante_adquisiciones', 'administrador', 'superadmin']) ||
                            auth()->user()->can('crear-requerimientos'))
                        <flux:sidebar.item icon="document-text" :href="route('adquisiciones.crear')"
                            :current="request()->routeIs('adquisiciones.crear')" wire:navigate>
                            {{ __('Solicitar Adquisición') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->hasRole(['administrador', 'superadmin']) || auth()->user()->can('aprobar-requerimientos'))
                        <flux:sidebar.item icon="shield-check" :href="route('adquisiciones.revision')"
                            :current="request()->routeIs('adquisiciones.revision')" wire:navigate>
                            {{ __('Bandeja de Revisión') }}
                        </flux:sidebar.item>

                        <flux:sidebar.item icon="shopping-cart" :href="route('adquisiciones.compras')"
                            :current="request()->routeIs('adquisiciones.compras')" wire:navigate>
                            {{ __('Recepción de Compras') }}
                        </flux:sidebar.item>
                    @endif

                    @if (auth()->user()->hasRole(['administrador', 'superadmin', 'ti']) || auth()->user()->can('ver-prestamos-general'))
                        <flux:sidebar.item icon="archive-box" :href="route('inventario.index')"
                            :current="request()->routeIs('inventario.index')" wire:navigate>
                            {{ __('Inventario General') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
            @endif

            @php
                $isTI =
                    auth()
                        ->user()
                        ->hasRole(['ti', 'administrador', 'superadmin']) || auth()->user()->can('gestionar-prestamos');
                $canSeePrestamosGroup =
                    ($isTI || auth()->user()->can('ver-prestamos-propios')) && ($isAdmin || $modulosPrestamos);
            @endphp
            @if ($canSeePrestamosGroup)
                <flux:sidebar.group :heading="__('Informática')" class="grid mt-4">
                    @if ($isTI)
                        <flux:sidebar.item icon="briefcase" :href="route('ti.prestamos.index')"
                            :current="request()->routeIs('ti.prestamos.*')" wire:navigate>
                            {{ __('Préstamos') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="clipboard-document-check" :href="route('ti.tareas.index')"
                            :current="request()->routeIs('ti.tareas.*')" wire:navigate>
                            {{ __('Tareas de TI') }}
                        </flux:sidebar.item>
                    @else
                        <flux:sidebar.item icon="briefcase" :href="route('ti.prestamos.mis_prestamos')"
                            :current="request()->routeIs('ti.prestamos.mis_prestamos')" wire:navigate>
                            {{ __('Mis Préstamos/Asignaciones') }}
                        </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
            @endif


            @if (auth()->user()->hasRole('superadmin') || auth()->user()->can('ver-tableros'))
                <flux:sidebar.group :heading="__('Proyectos y Tareas')" class="grid mt-4">
                    <flux:sidebar.item icon="view-columns" :href="route('tableros.index')"
                        :current="request()->routeIs('tableros.*')" wire:navigate>
                        {{ __('Tableros') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>
            @endif

        </flux:sidebar.nav>

        <flux:spacer />



        <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
    </flux:sidebar>

    <!-- Mobile User Menu -->
    <flux:header class="lg:hidden">
        <flux:sidebar.toggle class="lg:hidden shrink-0" icon="bars-2" inset="left" />

        <flux:spacer />

        <div class="flex items-center gap-2">
            <livewire:layout.notifications-bell />

            <flux:dropdown position="top" align="end">
                <flux:profile :initials="auth()->user()->initials()" icon-trailing="chevron-down" />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar :name="auth()->user()->name" :initials="auth()->user()->initials()" />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer" data-test="logout-button">
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </div>
    </flux:header>

    {{ $slot }}

    {{-- Toast para notificaciones globales --}}
    <flux:toast position="top right" />

    {{-- Indicador de tamaño de pantalla para depuración --}}
    @if (app()->isLocal())
        <div
            class="fixed bottom-4 right-4 z-50 flex items-center gap-1.5 rounded-full bg-zinc-900/90 dark:bg-zinc-100/90 px-3 py-1 font-mono text-[10px] font-bold text-zinc-100 dark:text-zinc-900 shadow-lg border border-zinc-700/50 dark:border-zinc-300/50 pointer-events-none">
            <span>Pantalla:</span>
            <span class="sm:hidden">XS (&lt; 640px)</span>
            <span class="hidden sm:inline md:hidden">SM (&gt;= 640px)</span>
            <span class="hidden md:inline lg:hidden">MD (&gt;= 768px)</span>
            <span class="hidden lg:inline xl:hidden">LG (&gt;= 1024px)</span>
            <span class="hidden xl:inline 2xl:hidden">XL (&gt;= 1280px)</span>
            <span class="hidden 2xl:inline">2XL (&gt;= 1536px)</span>
        </div>
    @endif

    @if (app()->isLocal())
        <livewire:layout.role-switcher />
    @endif

    @fluxScripts
    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.hook('request', ({
                fail
            }) => {
                fail(({
                    status,
                    content,
                    preventDefault
                }) => {
                    // Manejar silenciosamente problemas de red/servidor (502, 503, 504) y expiración de sesión (419)
                    // durante el polling en segundo plano para evitar modales molestos al usuario.
                    if ([419, 502, 503, 504].includes(status)) {
                        console.warn('Livewire: error de conexión temporal (' + status +
                            '). Reintentando...');
                        preventDefault();
                    }
                });
            });
        });
    </script>
</body>

</html>
