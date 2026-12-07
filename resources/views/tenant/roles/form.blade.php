@extends('tenant.layout')

@section('title', $role->exists ? 'Edit Role' : 'Create Role')

@section('content')
<div class="page-header" style="margin-bottom:20px;">
    <a href="{{ route('tenant.roles.index') }}" class="btn btn-secondary btn-sm">Back to roles</a>
    <h1 class="page-title" style="margin-top:12px;">{{ $role->exists ? 'Edit '.$role->name : 'Create a business role' }}</h1>
    <p class="muted">Edit this role’s responsibilities and choose its permissions across available modules and industries. Permission checks also apply to direct requests.</p>
</div>

<form method="post" action="{{ $role->exists ? route('tenant.roles.update', $role) : route('tenant.roles.store') }}" class="card" style="max-width:900px;padding:24px;">
    @csrf
    @if($role->exists) @method('PUT') @endif
    <div style="display:grid;grid-template-columns:1fr 2fr;gap:16px;">
        <x-input type="text" name="name" label="Role name" value="{{ old('name', $role->name) }}" :required="true" />
        <x-input type="text" name="description" label="Responsibilities" value="{{ old('description', $role->description) }}" />
    </div>

    @php
        $selected = old('permission_ids', $role->permissions->pluck('id')->all());
        $selectedInventoryCapabilities = old('inventory_capabilities', collect($inventoryCapabilityOptions)
            ->filter(fn ($capability, $label) => $inventoryFeatures[$label] ?? false)
            ->values()->all());
        $inventoryModuleSelected = (bool) old('inventory_module_enabled', $inventoryFeatures['Inventory module']);
    @endphp
    @if($protectedOwnerRole)
        <div class="alert alert-info" style="margin-top:16px;">The owner role’s responsibilities and display name are editable. Its owner identity and full-access grants stay protected to preserve tenant ownership and security.</div>
        <section class="card" style="margin-top:14px;padding:14px;">
            <h2 style="font-size:15px;margin:0 0 6px;">Protected owner access</h2>
            <p class="muted" style="margin:0;">This role retains owner access to all tenant modules. Use other roles to configure operational responsibilities and permissions.</p>
        </section>
    @else
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-top:18px;">
        <div>
            <h2 style="font-size:16px;margin:0 0 8px;">Permissions by operational area</h2>
            <p class="muted" style="font-size:13px;margin:0;">A role can combine responsibilities. Users receive the union of the permissions on their assigned roles.</p>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.BleMotion.openModal(document.getElementById('permission-guide-modal'))" aria-haspopup="dialog">
            <i class="bi bi-book"></i> Read me: permission guide
        </button>
    </div>
    @if($role->exists && !empty($recommendedPermissionNames))
        <button type="button" id="apply-role-recommendation" class="btn btn-secondary btn-sm" data-permissions='@json($recommendedPermissionNames)'>
            Use recommended permissions for this role
        </button>
        <small class="muted">This updates the selections below; save the role to apply them.</small>
    @endif
    @foreach($permissions as $group => $items)
        <fieldset style="border-radius:8px;padding:14px;margin:14px 0; box-shadow: var(--shadow-sm);">
            <legend style="font-weight:600;padding:0 6px;">{{ $group }}</legend>
            @if($group === 'Inventory')
                <input type="hidden" name="inventory_settings_present" value="1">
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:10px;margin-bottom:10px;">
                    @if($inventoryModuleAvailable)
                        <label style="display:flex;align-items:flex-start;gap:8px;">
                            <input type="hidden" name="inventory_module_enabled" value="0">
                            <input type="checkbox" name="inventory_module_enabled" value="1" @checked($inventoryModuleSelected)>
                            <span><strong style="font-size:13px;">Inventory module</strong></span>
                        </label>
                    @else
                        <label style="display:flex;align-items:flex-start;gap:8px;color:#64748b;">
                            <input type="checkbox" disabled>
                            <span><strong style="font-size:13px;">Inventory module</strong><small style="display:block;">Unavailable for this tenant</small></span>
                        </label>
                    @endif
                    @foreach($inventoryCapabilityOptions as $label => $capability)
                        <label style="display:flex;align-items:flex-start;gap:8px;">
                            <input type="checkbox" name="inventory_capabilities[]" value="{{ $capability }}" @checked(in_array($capability, $selectedInventoryCapabilities, true))>
                            <span><strong style="font-size:13px;">{{ $label }}</strong></span>
                        </label>
                    @endforeach
                </div>
                @error('inventory_capabilities.*') <small class="ui-error-text" style="display:block;margin:0 0 8px;">{{ $message }}</small> @enderror
            @endif
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:10px;">
                @foreach($items as $permission)
                    <label style="display:flex;align-items:flex-start;gap:8px;">
                        <input type="checkbox" name="permission_ids[]" value="{{ $permission->id }}" data-permission-name="{{ $permission->name }}" @checked(in_array($permission->id, $selected))>
                        <span><strong style="font-size:13px;">{{ $permission->name }}</strong><small style="display:block;color:#64748b;">{{ $permission->description }}</small></span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endforeach
    @endif

    <div style="display:flex;gap:10px;margin-top:20px;">
        <button class="btn" type="submit">{{ $role->exists ? 'Save role' : 'Create role' }}</button>
        <a href="{{ route('tenant.roles.index') }}" class="btn btn-secondary">Cancel</a>
    </div>
</form>

<div id="permission-guide-modal" class="modal-overlay" style="display:none;" aria-hidden="true">
    <section class="card motion-modal-panel" role="dialog" aria-modal="true" aria-labelledby="permission-guide-title" tabindex="-1" style="width:min(920px,96vw);max-height:88vh;overflow:auto;padding:22px;">
        <header style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:14px;">
            <div>
                <h2 id="permission-guide-title" style="font-size:20px;margin:0 0 5px;">Role permission guide</h2>
                <p class="muted" style="font-size:13px;margin:0;">Review what each permission allows before assigning it to this role.</p>
            </div>
            <button type="button" class="btn btn-secondary btn-sm" onclick="window.BleMotion.closeModal(document.getElementById('permission-guide-modal'))" aria-label="Close permission guide">Close</button>
        </header>

        <div class="card" style="padding:12px 14px;margin-bottom:14px;background:var(--color-neutral-50);">
            <strong style="font-size:13px;">How access works</strong>
            <p class="muted" style="font-size:12px;margin:4px 0 0;">A staff member receives the combined permissions from every assigned role. Tenant module settings, enabled workflows, assigned shop access, and other security checks can still limit an action. Grant only the permissions needed for the person’s work.</p>
        </div>

        <div style="display:grid;gap:10px;">
            @foreach($permissions as $group => $items)
                <details class="card" style="padding:0;overflow:hidden;" @if($loop->first) open @endif>
                    <summary style="cursor:pointer;padding:13px 16px;font-weight:600;display:flex;justify-content:space-between;gap:12px;">
                        <span>{{ $group }}</span>
                        <span class="muted" style="font-size:12px;font-weight:400;">{{ $items->count() }} permissions</span>
                    </summary>
                    <div style="display:grid;gap:8px;padding:0 12px 12px;">
                        @if($group === 'Inventory')
                            <section style="padding:12px;border:1px solid var(--clr-border);border-radius:8px;background:var(--color-neutral-50);">
                                <h3 style="font-size:14px;margin:0 0 4px;">Tenant inventory checklists ({{ count($inventorySettingsGuide) }})</h3>
                                <p class="muted" style="font-size:12px;margin:0 0 10px;">These switches configure inventory for the whole tenant. They are separate from the employee permissions listed below.</p>
                                <div style="display:grid;gap:8px;">
                                    @foreach($inventorySettingsGuide as $setting => $description)
                                        <article style="padding:9px 10px;border:1px solid var(--clr-border);border-radius:7px;background:var(--clr-surface);">
                                            <strong style="font-size:13px;">{{ $setting }}</strong>
                                            <p style="font-size:12px;line-height:1.5;color:#475569;margin:4px 0 0;">{{ $description }}</p>
                                        </article>
                                    @endforeach
                                </div>
                            </section>
                            <h3 style="font-size:14px;margin:8px 0 0;">Inventory staff permissions ({{ $items->count() }})</h3>
                        @endif
                        @foreach($items as $permission)
                            <article style="padding:11px 12px;border:1px solid var(--clr-border);border-radius:8px;background:var(--clr-surface);">
                                <strong style="font-size:13px;">{{ $permission->name }}</strong>
                                <p style="font-size:12px;line-height:1.5;color:#475569;margin:5px 0 0;">{{ $permissionGuide[$permission->name] ?? $permission->description }}</p>
                            </article>
                        @endforeach
                    </div>
                </details>
            @endforeach
        </div>
    </section>
</div>

@if($role->exists && !empty($recommendedPermissionNames))
    <script nonce="{{ request()->attributes->get('csp_nonce') }}">
        document.getElementById('apply-role-recommendation')?.addEventListener('click', event => {
            const recommended = new Set(JSON.parse(event.currentTarget.dataset.permissions || '[]'));
            document.querySelectorAll('[name="permission_ids[]"][data-permission-name]').forEach(input => {
                input.checked = recommended.has(input.dataset.permissionName);
            });
        });
    </script>
@endif
@endsection
