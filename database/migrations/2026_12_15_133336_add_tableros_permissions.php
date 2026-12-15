<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            Permission::firstOrCreate(['name' => 'ver-tableros', 'guard_name' => 'web']),
            Permission::firstOrCreate(['name' => 'crear-tableros', 'guard_name' => 'web']),
        ];

        $roles = Role::whereIn('name', ['superadmin', 'administrador', 'directivo', 'ti'])->get();
        foreach ($roles as $role) {
            $role->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::whereIn('name', ['ver-tableros', 'crear-tableros'])->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
