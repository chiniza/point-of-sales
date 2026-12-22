<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Http\Traits\ApiResponder;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    use ApiResponder;

    public function __construct(
        protected readonly AuditLogService $auditLogService
    ) {}

    /**
     * GET /api/v1/roles
     */
    public function listRoles(Request $request): JsonResponse
    {
        $roles = Role::query()
            ->with('permissions:id,name')
            ->when($request->input('search'), fn ($query, $search) => $query->where('name', 'like', '%'.$search.'%'))
            ->select('id', 'name')
            ->latest()
            ->paginate($this->perPage())
            ->withQueryString();

        return $this->paginated($roles);
    }

    /**
     * POST /api/v1/roles
     */
    public function storeRole(StoreRoleRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $role = Role::create(['name' => $validated['name'], 'guard_name' => 'web']);
        $role->givePermissionTo($validated['selectedPermission']);

        $this->auditLogService->log(
            event: 'role.created',
            module: 'roles',
            auditable: $role,
            description: 'Rol nuevo se creó.',
            after: [
                'name' => $role->name,
                'permissions' => $this->auditLogService->permissionNames($validated['selectedPermission']),
            ],
        );

        return $this->created($role->load('permissions:id,name'));
    }

    /**
     * PUT /api/v1/roles/{role}
     */
    public function updateRole(UpdateRoleRequest $request, Role $role): JsonResponse
    {
        abort_if($role->name === 'super-admin', 403, 'El rol de superadministrador no se puede modificar.');

        $validated = $request->validated();

        $beforePermissions = $role->permissions()->pluck('name')->all();
        $before = ['name' => $role->name, 'permissions' => array_values($beforePermissions)];

        $role->update(['name' => $validated['name']]);
        $role->syncPermissions($validated['selectedPermission']);

        $afterPermissions = $this->auditLogService->permissionNames($validated['selectedPermission']);

        $this->auditLogService->log(
            event: 'role.updated',
            module: 'roles',
            auditable: $role,
            description: 'Rol se actualizó.',
            before: $before,
            after: ['name' => $role->fresh()->name, 'permissions' => array_values($afterPermissions)],
        );

        if ($beforePermissions !== $afterPermissions) {
            $this->auditLogService->log(
                event: 'role.permission_changed',
                module: 'roles',
                auditable: $role,
                description: 'Permisos del rol se actualizaron.',
                before: ['permissions' => array_values($beforePermissions)],
                after: ['permissions' => array_values($afterPermissions)],
            );
        }

        return $this->ok($role->fresh()->load('permissions:id,name'));
    }

    /**
     * DELETE /api/v1/roles/{role}
     */
    public function destroyRole(Role $role): JsonResponse
    {
        abort_if($role->name === 'super-admin', 403, 'El rol de superadministrador no se puede eliminar.');

        $before = ['name' => $role->name, 'permissions' => $role->permissions()->pluck('name')->all()];

        $role->delete();

        $this->auditLogService->log(
            event: 'role.deleted',
            module: 'roles',
            auditable: $role,
            description: 'Rol se eliminó.',
            before: $before,
        );

        return $this->noContent();
    }
}
