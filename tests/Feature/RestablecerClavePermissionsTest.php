<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function createSchoolForRestablecerTest(): int
{
    return DB::table('schools')->insertGetId([
        'name' => 'Colegio Permisos Test',
        'domain' => 'permisos-test.cl',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('users with only ver-estudiantes or gestionar-funcionarios cannot access restablecer clave', function () {
    $schoolId = createSchoolForRestablecerTest();
    app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

    $docente = User::factory()->create([
        'current_school_id' => $schoolId,
        'email' => 'docente@permisos-test.cl',
    ]);
    $docente->syncRolesForSchool($schoolId, ['docente']);

    $docenteRole = Role::where('team_id', $schoolId)->where('name', 'docente')->first();
    $docenteRole->givePermissionTo([
        Permission::findOrCreate('ver-estudiantes', 'web'),
        Permission::findOrCreate('gestionar-funcionarios', 'web'),
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($docente)
        ->get(route('usuarios.restablecer_clave'))
        ->assertForbidden();

    $this->actingAs($docente)
        ->get(route('restablecer_clave.imprimir', ['tipo' => 'funcionario', 'id' => $docente->id]))
        ->assertForbidden();
});

test('superadmin can access restablecer clave', function () {
    $schoolId = createSchoolForRestablecerTest();
    app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

    $superadmin = User::factory()->create([
        'current_school_id' => $schoolId,
        'email' => 'superadmin@permisos-test.cl',
    ]);
    $superadmin->syncRolesForSchool($schoolId, ['superadmin']);

    $this->actingAs($superadmin)
        ->get(route('usuarios.restablecer_clave'))
        ->assertOk()
        ->assertSee('Restablecer Contraseña');
});

test('role with restablecer-contrasenas permission can access module and print endpoint', function () {
    $schoolId = createSchoolForRestablecerTest();
    app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

    $admin = User::factory()->create([
        'current_school_id' => $schoolId,
        'email' => 'admin@permisos-test.cl',
    ]);
    $admin->syncRolesForSchool($schoolId, ['administrador']);

    $adminRole = Role::where('team_id', $schoolId)->where('name', 'administrador')->first();
    $adminRole->givePermissionTo(Permission::findOrCreate('restablecer-contrasenas', 'web'));

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($admin)
        ->get(route('usuarios.restablecer_clave'))
        ->assertOk()
        ->assertSee('Restablecer Contraseña');

    $this->actingAs($admin)
        ->get(route('restablecer_clave.imprimir', ['tipo' => 'funcionario', 'id' => $admin->id]))
        ->assertOk();
});

test('restablecer-contrasenas permission is listed in roles and permissions module', function () {
    $schoolId = createSchoolForRestablecerTest();
    app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

    $superadmin = User::factory()->create([
        'current_school_id' => $schoolId,
        'email' => 'superadmin-rp@permisos-test.cl',
    ]);
    $superadmin->syncRolesForSchool($schoolId, ['superadmin']);

    $this->actingAs($superadmin);

    Livewire::test('pages::admin.roles_permissions')
        ->assertSee('restablecer-contrasenas')
        ->assertSee('Ver módulo Restablecer Contraseña e imprimir comprobantes de credenciales');
});

test('print views render local svg qr codes for fullcollege ios and android apps', function () {
    $schoolId = createSchoolForRestablecerTest();
    app(PermissionRegistrar::class)->setPermissionsTeamId($schoolId);

    $superadmin = User::factory()->create([
        'current_school_id' => $schoolId,
        'email' => 'superadmin-qr@permisos-test.cl',
    ]);
    $superadmin->syncRolesForSchool($schoolId, ['superadmin']);

    foreach (['a4', 'pos80'] as $format) {
        $this->actingAs($superadmin)
            ->get(route('restablecer_clave.imprimir', [
                'tipo' => 'funcionario',
                'id' => $superadmin->id,
                'format' => $format,
                'incluir_fullcollege' => 1,
                'fullcollege_user' => '12345678',
            ]))
            ->assertOk()
            ->assertSee('<svg', false)
            ->assertSee('QR iPhone Fullcollege Apoderados')
            ->assertSee('QR Android Fullcollege Apoderados')
            ->assertDontSee('api.qrserver.com');
    }
});
