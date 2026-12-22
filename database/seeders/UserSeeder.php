<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * DORMIDO (TMHC/MX): datos de demostración del restaurante indonesio
 * original (Cafeatrya). No forma parte de DatabaseSeeder y NO debe
 * correrse en producción ni en la tienda real; solo lo invoca
 * DemoSeeder de forma explícita y optativa. Los textos de ejemplo
 * que queden en indonesio/inglés son datos demo dormidos, no textos
 * de la interfaz.
 */
class UserSeeder extends Seeder
{
    /**
     * Ejecuta la siembra de la base de datos (usuarios demo).
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admin = User::updateOrCreate(
            ['email' => 'arya@gmail.com'],
            [
                'name' => 'Arya Dwi Putra',
                'password' => Hash::make('password'),
            ]
        );

        $superAdminRole = Role::where('name', 'super-admin')->first();
        $permissions = Permission::all();

        if ($superAdminRole) {
            $admin->syncRoles([$superAdminRole->name]);
        }

        $admin->syncPermissions($permissions);
        $admin->markEmailAsVerified();

        $outlets = Outlet::whereIn('code', ['TJH', 'CBN', 'BGT'])->get();
        if ($outlets->isNotEmpty()) {
            $admin->outlets()->sync($outlets->mapWithKeys(fn (Outlet $outlet) => [
                $outlet->id => ['is_default' => $outlet->code === 'TJH'],
            ])->all());
        }

        $manager = User::updateOrCreate(
            ['email' => 'manager@gmail.com'],
            [
                'name' => 'Gerente Bogor',
                'password' => Hash::make('password'),
            ]
        );

        $managerRole = Role::where('name', 'manager')->first();
        $manager->markEmailAsVerified();

        $managerOutlets = $outlets->whereIn('code', ['TJH', 'CBN'])->values();
        if ($managerOutlets->isNotEmpty()) {
            $manager->outlets()->sync($managerOutlets->mapWithKeys(fn (Outlet $outlet) => [
                $outlet->id => ['is_default' => $outlet->code === 'TJH'],
            ])->all());
        }

        if ($managerRole) {
            $manager->syncRoles([$managerRole->name]);
            $manager->syncPermissions([]);
        }

        $cashierRole = Role::where('name', 'cashier')->first();
        $transactionsPermission = Permission::where('name', 'transactions-access')->first();

        $staff = [
            ['email' => 'cashier@gmail.com', 'name' => 'Cajero Tajurhalang', 'outlet' => 'TJH'],
            ['email' => 'barista@gmail.com', 'name' => 'Barista Cibinong', 'outlet' => 'CBN'],
            ['email' => 'barista2@gmail.com', 'name' => 'Barista Bogor Tengah', 'outlet' => 'BGT'],
        ];

        foreach ($staff as $row) {
            $user = User::updateOrCreate(
                ['email' => $row['email']],
                [
                    'name' => $row['name'],
                    'password' => Hash::make('password'),
                ]
            );

            $user->markEmailAsVerified();

            $outlet = $outlets->firstWhere('code', $row['outlet']);
            if ($outlet) {
                $user->outlets()->sync([$outlet->id => ['is_default' => true]]);
            }

            if ($cashierRole) {
                $user->syncRoles([$cashierRole->name]);
                $user->syncPermissions([]);

                continue;
            }

            $user->syncPermissions($transactionsPermission ? [$transactionsPermission] : []);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
