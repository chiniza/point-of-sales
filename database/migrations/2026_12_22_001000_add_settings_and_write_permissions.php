<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * P0-6/P0-9: permisos de escritura que faltaban.
 *
 * - store-settings-*: tienda/marca/impresora/lealtad/metas/courier pedían
 *   solo dashboard-access (el cajero lo tiene).
 * - suppliers-create/update/delete: el CRUD de proveedores colgaba del
 *   permiso de lectura suppliers-access (web y API).
 * - rentals-override: negociar tarifa/depósito/mora/periodos de una renta.
 *
 * Idempotente: crea los permisos si faltan y los asigna a super-admin y
 * manager si esos roles ya existen (instalaciones vivas sin re-seed).
 * El cajero no los recibe. Los tokens API existentes deben re-loguearse
 * para estampar las nuevas abilities.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $permissions = [
        'store-settings-access',
        'store-settings-update',
        'suppliers-create',
        'suppliers-update',
        'suppliers-delete',
        'rentals-override',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        foreach ($this->permissions as $name) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $name,
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', $this->permissions)
            ->where('guard_name', 'web')
            ->pluck('id');
        $roleIds = DB::table('roles')
            ->whereIn('name', ['super-admin', 'manager'])
            ->where('guard_name', 'web')
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }

        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', $this->permissions)
            ->where('guard_name', 'web')
            ->pluck('id');

        if (Schema::hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        }
        if (Schema::hasTable('model_has_permissions')) {
            DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        }

        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
