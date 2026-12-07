<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantActivityLog;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Services\ModuleService;
use App\Services\TenantCapabilities;
use App\Services\TenantContext;
use App\Services\TenantPermissionGuide;
use App\Services\TenantRoleTemplateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenantRoleController extends Controller
{
    public function index(TenantRoleTemplateService $templates): View
    {
        $tenant = $this->tenant();
        $templates->ensurePermissionCatalog();

        return view('tenant.roles.index', [
            'tenant' => $tenant,
            'roles' => TenantRole::query()->where('tenant_id', $tenant->id)
                ->with('permissions')->withCount('users')->orderBy('name')->get(),
        ]);
    }

    public function create(TenantRoleTemplateService $templates, TenantCapabilities $capabilities, ModuleService $modules, TenantPermissionGuide $permissionGuide): View
    {
        $tenant = $this->tenant();
        $templates->ensurePermissionCatalog();

        return view('tenant.roles.form', [
            'role' => new TenantRole,
            'protectedOwnerRole' => false,
            'permissions' => $this->permissionOptions($templates),
            'inventoryFeatures' => $this->inventoryFeatures($tenant, $capabilities, $modules),
            'inventoryModuleAvailable' => $modules->isInventoryModuleAvailable($tenant),
            'inventoryCapabilityOptions' => $this->inventoryCapabilityOptions(),
            'permissionGuide' => $permissionGuide->details(),
            'inventorySettingsGuide' => $permissionGuide->inventorySettingDetails(),
        ]);
    }

    public function store(Request $request, TenantCapabilities $tenantCapabilities, ModuleService $modules): RedirectResponse
    {
        $tenant = $this->tenant();
        $templates = app(TenantRoleTemplateService::class);
        $templates->ensurePermissionCatalog();
        $validated = $this->validateRole($request, $templates);
        $role = DB::transaction(function () use ($validated, $tenant, $request, $tenantCapabilities, $modules): TenantRole {
            $slug = Str::slug($validated['name']);
            abort_if($slug === '' || $slug === 'owner', 422, 'This role name is reserved.');
            abort_if(TenantRole::query()->where('tenant_id', $tenant->id)->where('slug', $slug)->exists(), 422, 'A role with this name already exists.');

            $role = TenantRole::query()->create([
                'tenant_id' => $tenant->id,
                'name' => $validated['name'],
                'slug' => $slug,
                'description' => $validated['description'] ?? null,
                'is_system' => false,
            ]);
            $role->permissions()->sync($validated['permission_ids'] ?? []);
            $this->recordRoleChange($request, 'tenant.role.created', $role, null, $this->snapshot($role));
            $this->saveInventoryConfiguration($request, $tenant, $validated, $tenantCapabilities, $modules);

            return $role;
        });

        return redirect()->route('tenant.roles.index')->with('success', "Role '{$role->name}' created.");
    }

    public function edit(TenantRole $role, TenantRoleTemplateService $templates, TenantCapabilities $capabilities, ModuleService $modules, TenantPermissionGuide $permissionGuide): View
    {
        $this->assertTenantRole($role);
        $tenant = $this->tenant();
        $templates->ensurePermissionCatalog();

        return view('tenant.roles.form', [
            'role' => $role->load('permissions'),
            'protectedOwnerRole' => $role->slug === 'owner',
            'permissions' => $this->permissionOptions($templates),
            'inventoryFeatures' => $this->inventoryFeatures($tenant, $capabilities, $modules),
            'inventoryModuleAvailable' => $modules->isInventoryModuleAvailable($tenant),
            'inventoryCapabilityOptions' => $this->inventoryCapabilityOptions(),
            'permissionGuide' => $permissionGuide->details(),
            'inventorySettingsGuide' => $permissionGuide->inventorySettingDetails(),
            'recommendedPermissionNames' => $templates->recommendedPermissionsForRole($role->slug, $tenant->industry),
        ]);
    }

    public function update(Request $request, TenantRole $role, TenantRoleTemplateService $templates, TenantCapabilities $tenantCapabilities, ModuleService $modules): RedirectResponse
    {
        $this->assertTenantRole($role);
        if ($role->slug === 'owner') {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:100'],
                'description' => ['nullable', 'string', 'max:1000'],
            ]);
            DB::transaction(function () use ($validated, $role, $request): void {
                $before = $this->snapshot($role);
                $role->update(['name' => $validated['name'], 'description' => $validated['description'] ?? null]);
                $this->recordRoleChange($request, 'tenant.role.updated', $role, $before, $this->snapshot($role->fresh()));
            });

            return redirect()->route('tenant.roles.index')->with('success', "Role '{$role->name}' updated. Owner access and permissions remain protected.");
        }
        $templates->ensurePermissionCatalog();
        $validated = $this->validateRole($request, $templates);

        DB::transaction(function () use ($validated, $role, $request, $tenantCapabilities, $modules): void {
            $before = $this->snapshot($role);
            $slug = Str::slug($validated['name']);
            abort_if($slug === '' || $slug === 'owner', 422, 'This role name is reserved.');
            abort_if(TenantRole::query()->where('tenant_id', $role->tenant_id)->where('slug', $slug)->where('id', '!=', $role->id)->exists(), 422, 'A role with this name already exists.');

            $role->update([
                'name' => $validated['name'],
                'slug' => $slug,
                'description' => $validated['description'] ?? null,
            ]);
            $role->permissions()->sync($validated['permission_ids'] ?? []);
            $this->recordRoleChange($request, 'tenant.role.updated', $role, $before, $this->snapshot($role->fresh()));
            $this->saveInventoryConfiguration($request, $this->tenant(), $validated, $tenantCapabilities, $modules);
        });

        return redirect()->route('tenant.roles.index')->with('success', "Role '{$role->name}' updated.");
    }

    public function destroy(Request $request, TenantRole $role): RedirectResponse
    {
        $this->assertTenantRole($role);
        abort_if($role->is_system, 403, 'Built-in roles cannot be deleted.');
        abort_if($role->users()->exists(), 409, 'Reassign staff before deleting this role.');

        DB::transaction(function () use ($request, $role): void {
            $before = $this->snapshot($role);
            $role->delete();
            $this->recordRoleChange($request, 'tenant.role.deleted', $role, $before, null);
        });

        return redirect()->route('tenant.roles.index')->with('success', 'Role deleted.');
    }

    private function validateRole(Request $request, TenantRoleTemplateService $templates): array
    {
        $supportedIds = TenantPermission::query()
            ->whereIn('name', array_keys($templates->permissionDefinitions()))
            ->pluck('id')->all();

        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'permission_ids' => ['nullable', 'array'],
            'permission_ids.*' => ['integer', 'distinct', Rule::in($supportedIds)],
            'inventory_settings_present' => ['sometimes', 'accepted'],
            'inventory_capabilities' => ['nullable', 'array'],
            'inventory_capabilities.*' => ['string', Rule::in(array_values($this->inventoryCapabilityOptions()))],
            'inventory_module_enabled' => ['sometimes', 'boolean'],
        ]);
    }

    /** @param array<string, mixed> $validated */
    private function saveInventoryConfiguration(
        Request $request,
        Tenant $tenant,
        array $validated,
        TenantCapabilities $tenantCapabilities,
        ModuleService $modules,
    ): void {
        if (empty($validated['inventory_settings_present'])) {
            return;
        }

        $current = $tenantCapabilities->all($tenant);
        $before = [];
        $after = [];
        $options = $this->inventoryCapabilityOptions();
        $selected = collect($validated['inventory_capabilities'] ?? [])->unique()->all();
        $moduleWasEnabled = $modules->isInventoryAccessible($tenant);
        $settings = $tenant->settings ?? [];

        if (array_key_exists('inventory_module_enabled', $validated)) {
            if ((bool) $validated['inventory_module_enabled']) {
                abort_unless($modules->isInventoryModuleAvailable($tenant), 422, 'Inventory module is not available for this tenant.');
                data_forget($settings, 'modules.inventory_enabled');
            } else {
                data_set($settings, 'modules.inventory_enabled', false);
            }
        }

        $capabilities = data_get($settings, 'capabilities', []);
        $capabilities = is_array($capabilities) ? $capabilities : [];
        foreach ($options as $capability) {
            $before[$capability] = (bool) ($current[$capability] ?? false);
            $after[$capability] = in_array($capability, $selected, true);
            $capabilities[$capability] = $after[$capability];
        }
        $settings['capabilities'] = $capabilities;

        $tenant->forceFill(['settings' => $settings])->save();
        $moduleIsEnabled = $modules->isInventoryAccessible($tenant);

        if ($before !== $after || $moduleWasEnabled !== $moduleIsEnabled) {
            TenantActivityLog::query()->create([
                'tenant_id' => $tenant->id,
                'shop_id' => null,
                'user_id' => $request->user()->id,
                'action' => 'tenant.inventory.capabilities.updated',
                'route_name' => $request->route()?->getName(),
                'subject_type' => Tenant::class,
                'subject_id' => (string) $tenant->id,
                'subject_label' => $tenant->name,
                'occurred_at' => now(),
                'context' => [
                    'before' => ['Inventory module' => $moduleWasEnabled] + $before,
                    'after' => ['Inventory module' => $moduleIsEnabled] + $after,
                ],
            ]);
        }
    }

    private function permissionOptions(TenantRoleTemplateService $templates): Collection
    {
        return TenantPermission::query()
            ->whereIn('name', array_keys($templates->permissionDefinitions()))
            ->orderBy('group')->orderBy('name')->get()->groupBy('group');
    }

    /** @return array<string, bool> */
    private function inventoryFeatures(Tenant $tenant, TenantCapabilities $capabilities, ModuleService $modules): array
    {
        $resolved = $capabilities->all($tenant);

        return [
            'Inventory module' => $modules->isInventoryAccessible($tenant),
            'Direct product stock deduction' => $resolved[TenantCapabilities::DIRECT_SALES],
            'Recipes / ingredient deductions' => $resolved[TenantCapabilities::RECIPES],
            'Bills of materials' => $resolved[TenantCapabilities::BOM],
            'Production' => $resolved[TenantCapabilities::PRODUCTION],
            'Service consumption' => $resolved[TenantCapabilities::SERVICE_CONSUMPTION],
            'Unit conversions' => $resolved[TenantCapabilities::UNIT_CONVERSIONS],
            'Batch tracking' => $resolved[TenantCapabilities::BATCH_TRACKING],
            'Expiry tracking' => $resolved[TenantCapabilities::EXPIRY_TRACKING],
            'Multiple locations' => $resolved[TenantCapabilities::MULTIPLE_LOCATIONS],
            'Negative stock' => $resolved[TenantCapabilities::NEGATIVE_STOCK],
        ];
    }

    /** @return array<string, string> Label => capability key. */
    private function inventoryCapabilityOptions(): array
    {
        return [
            'Direct product stock deduction' => TenantCapabilities::DIRECT_SALES,
            'Recipes / ingredient deductions' => TenantCapabilities::RECIPES,
            'Bills of materials' => TenantCapabilities::BOM,
            'Production' => TenantCapabilities::PRODUCTION,
            'Service consumption' => TenantCapabilities::SERVICE_CONSUMPTION,
            'Unit conversions' => TenantCapabilities::UNIT_CONVERSIONS,
            'Batch tracking' => TenantCapabilities::BATCH_TRACKING,
            'Expiry tracking' => TenantCapabilities::EXPIRY_TRACKING,
            'Multiple locations' => TenantCapabilities::MULTIPLE_LOCATIONS,
            'Negative stock' => TenantCapabilities::NEGATIVE_STOCK,
        ];
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        return $tenant;
    }

    private function assertTenantRole(TenantRole $role): void
    {
        abort_unless((int) $role->tenant_id === (int) $this->tenant()->id, 404);
    }

    private function snapshot(TenantRole $role): array
    {
        return [
            'name' => $role->name,
            'slug' => $role->slug,
            'description' => $role->description,
            'permissions' => $role->permissions()->orderBy('name')->pluck('name')->all(),
        ];
    }

    private function recordRoleChange(Request $request, string $action, TenantRole $role, ?array $before, ?array $after): void
    {
        TenantActivityLog::query()->create([
            'tenant_id' => $role->tenant_id,
            'shop_id' => null,
            'user_id' => $request->user()->id,
            'action' => $action,
            'route_name' => $request->route()?->getName(),
            'subject_type' => TenantRole::class,
            'subject_id' => (string) $role->id,
            'subject_label' => $role->name,
            'occurred_at' => now(),
            'context' => ['before' => $before, 'after' => $after],
        ]);
    }
}
