<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $permissionId = DB::table('platform_permissions')
            ->where('name', 'platform.tenants.update')
            ->value('id');

        if (! $permissionId) {
            DB::table('platform_permissions')->insertOrIgnore([
                'name' => 'platform.tenants.update',
                'area' => 'tenants',
                'action' => 'update',
                'description' => 'Tenants update',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $permissionId = DB::table('platform_permissions')
                ->where('name', 'platform.tenants.update')
                ->value('id');
        }

        if (! $permissionId) {
            return;
        }

        $roleIds = DB::table('platform_roles')
            ->whereIn('slug', ['super-administrator', 'platform-operations-administrator'])
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('platform_permission_role')->insertOrIgnore([
                'platform_permission_id' => $permissionId,
                'platform_role_id' => $roleId,
            ]);
        }
    }

    public function down(): void
    {
        // Keep permission and role assignments intact on rollback to avoid breaking active platform admins.
    }
};
