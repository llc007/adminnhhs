<?php

use App\Models\KanbanBoard;
use App\Models\KanbanCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function crearContextoEscuela(): int
{
    return DB::table('schools')->insertGetId([
        'name' => 'Colegio Prueba',
        'domain' => 'prueba.cl',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function crearUsuarioConRol(int $schoolId, string $rol, array $permisos = ['ver-tableros', 'crear-tableros']): User
{
    $user = User::factory()->create(['current_school_id' => $schoolId]);
    $user->syncRolesForSchool($schoolId, [$rol]);

    if ($rol !== 'estudiante' && ! empty($permisos)) {
        app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);
        $role = Role::where('team_id', $schoolId)->where('name', $rol)->first();
        if ($role) {
            foreach ($permisos as $permName) {
                $role->givePermissionTo(Permission::findOrCreate($permName, 'web'));
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    return $user;
}

test('crear tablero genera las cuatro columnas por defecto y asigna al creador como miembro', function () {
    $schoolId = crearContextoEscuela();
    $user = crearUsuarioConRol($schoolId, 'ti');
    $this->actingAs($user);

    Livewire::test('pages::tableros.index')
        ->call('abrirModalCrear', 'TI')
        ->set('nombre', 'Infraestructura TI')
        ->set('descripcion', 'Proyectos puntuales de TI')
        ->set('area', 'TI')
        ->set('color', 'indigo')
        ->call('guardarTablero')
        ->assertHasNoErrors();

    $board = KanbanBoard::where('nombre', 'Infraestructura TI')->first();
    expect($board)->not->toBeNull();
    expect($board->columns()->pluck('nombre')->all())->toBe([
        'Backlog',
        'Pendientes',
        'En curso',
        'Finalizadas',
    ]);
    expect($board->columns()->where('nombre', 'Finalizadas')->first()->is_done)->toBeTrue();
    expect($board->members()->where('users.id', $user->id)->exists())->toBeTrue();
});

test('visibilidad respeta miembros, rol de acceso y administradores', function () {
    $schoolId = crearContextoEscuela();
    $creador = crearUsuarioConRol($schoolId, 'ti');
    $miembro = crearUsuarioConRol($schoolId, 'inspector');
    $conRol = crearUsuarioConRol($schoolId, 'ti');
    $sinAcceso = crearUsuarioConRol($schoolId, 'docente');
    $admin = crearUsuarioConRol($schoolId, 'administrador');
    $estudiante = crearUsuarioConRol($schoolId, 'estudiante');

    $this->actingAs($creador);
    $board = KanbanBoard::create([
        'nombre' => 'Tablero TI Privado',
        'area' => 'TI',
        'color' => 'sky',
        'rol_acceso' => 'ti',
        'creado_por' => $creador->id,
    ]);
    $board->crearColumnasPorDefecto();
    $board->members()->attach($miembro->id, ['rol' => 'miembro']);

    // Miembro invitado puede entrar
    $this->actingAs($miembro)->get(route('tableros.show', $board))->assertOk();

    // Usuario con el rol_acceso puede entrar
    $this->actingAs($conRol)->get(route('tableros.show', $board))->assertOk();

    // Administrador puede entrar
    $this->actingAs($admin)->get(route('tableros.show', $board))->assertOk();

    // Docente sin acceso recibe 403
    $this->actingAs($sinAcceso)->get(route('tableros.show', $board))->assertForbidden();

    // Estudiante no puede entrar al índice de tableros
    $this->actingAs($estudiante)->get(route('tableros.index'))->assertForbidden();
});

test('se pueden añadir columnas, crear tarjetas, moverlas por drag and drop y registrar logs', function () {
    $schoolId = crearContextoEscuela();
    $user = crearUsuarioConRol($schoolId, 'ti');
    $this->actingAs($user);

    $board = KanbanBoard::create([
        'nombre' => 'Proyectos Redes',
        'area' => 'TI',
        'color' => 'emerald',
        'creado_por' => $user->id,
    ]);
    $board->crearColumnasPorDefecto();

    $backlog = $board->columns()->where('nombre', 'Backlog')->first();
    $finalizadas = $board->columns()->where('nombre', 'Finalizadas')->first();

    // Añadir columna personalizada + crear tarjeta con descripción y fecha límite opcionales
    Livewire::test('pages::tableros.show', ['board' => $board])
        ->set('newColumnName', 'En revisión')
        ->set('newColumnColor', 'violet')
        ->call('crearColumna')
        ->assertHasNoErrors()
        ->assertSee('En revisión')
        ->call('abrirModalCrearTarjeta', $backlog->id)
        ->set('createTitulo', 'Migrar Switch Core')
        ->set('createDescripcion', 'Planificar ventana de mantención el viernes.')
        ->set('createPrioridad', 'alta')
        ->set('createFechaLimite', now()->addDays(5)->toDateString())
        ->call('crearTarjetaCompleta')
        ->assertHasNoErrors()
        ->assertSee('Migrar Switch Core');

    $card = KanbanCard::where('titulo', 'Migrar Switch Core')->first();
    expect($card)->not->toBeNull();
    expect($card->completed_at)->toBeNull();

    // Mover tarjeta a Finalizadas (marca completed_at y registra log de sistema) y agregar log manual
    Livewire::test('pages::tableros.show', ['board' => $board])
        ->call('moverTarea', $card->id, 0, $finalizadas->id)
        ->call('abrirTarjeta', $card->id)
        ->set('nuevoLog', 'Switch migrado sin pérdida de paquetes.')
        ->call('agregarLog')
        ->assertHasNoErrors()
        ->assertSee('Switch migrado sin pérdida de paquetes.');

    $card->refresh();
    expect($card->kanban_column_id)->toBe($finalizadas->id);
    expect($card->completed_at)->not->toBeNull();
    expect($card->logs()->where('tipo', 'comentario')->count())->toBe(1);
    expect($card->logs()->where('tipo', 'sistema')->count())->toBeGreaterThanOrEqual(2);
});

test('eliminar columna con tarjetas las mueve a la primera columna disponible', function () {
    $schoolId = crearContextoEscuela();
    $user = crearUsuarioConRol($schoolId, 'ti');
    $this->actingAs($user);

    $board = KanbanBoard::create([
        'nombre' => 'Soporte',
        'area' => 'TI',
        'color' => 'zinc',
        'creado_por' => $user->id,
    ]);
    $board->crearColumnasPorDefecto();

    $backlog = $board->columns()->where('nombre', 'Backlog')->first();
    $enCurso = $board->columns()->where('nombre', 'En curso')->first();

    $card = KanbanCard::create([
        'kanban_board_id' => $board->id,
        'kanban_column_id' => $enCurso->id,
        'titulo' => 'Revisar UPS Sala Servidores',
        'prioridad' => 'media',
        'creado_por' => $user->id,
        'position' => 0,
    ]);

    Livewire::test('pages::tableros.show', ['board' => $board])
        ->call('solicitarEliminarColumna', $enCurso->id)
        ->call('confirmarEliminarColumna')
        ->assertHasNoErrors();

    $card->refresh();
    expect($card->kanban_column_id)->toBe($backlog->id);
    expect($board->columns()->where('id', $enCurso->id)->exists())->toBeFalse();
});

test('se puede asignar y cambiar el color de una tarjeta usando la paleta permitida', function () {
    $schoolId = crearContextoEscuela();
    $user = crearUsuarioConRol($schoolId, 'ti');
    $this->actingAs($user);

    $board = KanbanBoard::create([
        'nombre' => 'Proyectos TI',
        'area' => 'TI',
        'color' => 'indigo',
        'creado_por' => $user->id,
    ]);
    $board->crearColumnasPorDefecto();
    $backlog = $board->columns()->first();

    Livewire::test('pages::tableros.show', ['board' => $board])
        ->call('abrirModalCrearTarjeta', $backlog->id)
        ->set('createTitulo', 'Actualizar Firmware APs')
        ->set('createColor', 'sky')
        ->call('crearTarjetaCompleta')
        ->assertHasNoErrors();

    $card = KanbanCard::where('titulo', 'Actualizar Firmware APs')->first();
    expect($card->color)->toBe('sky');

    Livewire::test('pages::tableros.show', ['board' => $board])
        ->call('abrirTarjeta', $card->id)
        ->call('cambiarColorTarjeta', 'amber')
        ->assertSet('cardColor', 'amber');

    $card->refresh();
    expect($card->color)->toBe('amber');
});

test('tablero kanban incluye configuracion tactil de arrastre para no bloquear el scroll en movil', function () {
    $schoolId = crearContextoEscuela();
    $user = crearUsuarioConRol($schoolId, 'ti');
    $this->actingAs($user);

    $board = KanbanBoard::create([
        'nombre' => 'Tablero Movil',
        'area' => 'TI',
        'color' => 'sky',
        'creado_por' => $user->id,
    ]);
    $board->crearColumnasPorDefecto();

    $this->get(route('tableros.show', $board))
        ->assertOk()
        ->assertSee('delayOnTouchOnly: true', false)
        ->assertSee('touchStartThreshold: 5', false)
        ->assertSee('supportPointer: false', false)
        ->assertSee('fallbackOnBody: true', false);
});

test('el acceso al modulo de tableros respeta los permisos ver-tableros y crear-tableros', function () {
    $schoolId = crearContextoEscuela();

    $sinPermiso = crearUsuarioConRol($schoolId, 'docente', []);
    $soloVer = crearUsuarioConRol($schoolId, 'inspector', ['ver-tableros']);
    $superadmin = crearUsuarioConRol($schoolId, 'superadmin', []);

    // Sin permiso ver-tableros -> 403
    $this->actingAs($sinPermiso)
        ->get(route('tableros.index'))
        ->assertForbidden();

    // Con ver-tableros puede ver el índice, pero no crear tableros
    $this->actingAs($soloVer)
        ->get(route('tableros.index'))
        ->assertOk()
        ->assertDontSee('wire:click="abrirModalCrear"', false);

    $this->actingAs($soloVer);
    Livewire::test('pages::tableros.index')
        ->call('abrirModalCrear')
        ->assertForbidden();

    // Superadmin siempre puede acceder y los permisos aparecen en Roles y Permisos
    $this->actingAs($superadmin)
        ->get(route('tableros.index'))
        ->assertOk()
        ->assertSee('Nuevo Tablero');

    Livewire::test('pages::admin.roles_permissions')
        ->assertSee('ver-tableros')
        ->assertSee('crear-tableros');
});
