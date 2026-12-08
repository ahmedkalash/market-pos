<?php

namespace Database\Seeders;

use App\Enums\Roles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissionsList = Arr::flatten(config('company_permissions.permissions', []));
        $guardName = 'web';
        //        $superAdminName = Roles::SUPER_ADMIN->value;

        // Clear permission cache
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        if ($this->command) {
            $this->command->info('Starting Role & Permission synchronization (Seeder)...');
        }

        // 1. Prepare Upsert Data
        $upsertData = $this->prepareUpsertData($permissionsList, $guardName);

        // 2. Perform Upsert
        $this->performUpsert($upsertData, $guardName, $permissionsList);

        // Refresh permission cache so newly upserted permissions are visible to syncPermissions()
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // 3. Ensure every existing company_admin role stays synced with all company permissions
        $this->syncCompanyAdminPermissions($permissionsList, $guardName);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        //        // super admin will be handled later, it will have its own admin table and guard
        //        $superAdmin = Role::firstOrCreate([
        //            'name' => Roles::SUPER_ADMIN->value,
        //            'guard_name' => $guardName,
        //            'company_id' => null, // Global role
        //        ]);
        //        $superAdmin->syncPermissions(Permission::where('guard_name', $guardName)->get());

        if ($this->command) {
            $this->command->info('Role & Permission synchronization completed.');
        }
    }

    private function prepareUpsertData(array $permissionsList, string $guardName): array
    {
        $now = now();
        $upsertData = [];
        foreach ($permissionsList as $permission) {
            $upsertData[] = [
                'name' => $permission,
                'guard_name' => $guardName,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $upsertData;
    }

    private function performUpsert(array $upsertData, string $guardName, array $permissionsList): void
    {
        $tableName = config('permission.table_names.permissions');
        DB::table($tableName)->upsert(
            $upsertData,
            ['name', 'guard_name'],
            ['updated_at']
        );

        if ($this->command) {
            $this->command->info('Upserted '.count($upsertData).' permissions from config.');
        }

        $deletedCount = DB::table($tableName)
            ->where('guard_name', $guardName)
            ->whereNotIn('name', $permissionsList)
            ->delete();

        if ($deletedCount > 0 && $this->command) {
            $this->command->warn('Deleted '.$deletedCount.' stale permissions from the database.');
        }
    }

    /**
     * Sync all configured permissions to every existing company_admin role without modifying other roles.
     *
     * @param  array<int, string>  $permissionsList
     */
    private function syncCompanyAdminPermissions(array $permissionsList, string $guardName): void
    {
        $previousTeamId = getPermissionsTeamId();
        $syncedCount = 0;

        try {
            Role::query()
                ->where('name', Roles::COMPANY_ADMIN->value)
                ->where('guard_name', $guardName)
                ->whereNotNull('company_id')
                ->chunkById(100, function ($roles) use ($permissionsList, &$syncedCount): void {
                    foreach ($roles as $role) {
                        setPermissionsTeamId($role->company_id);
                        $role->syncPermissions($permissionsList);
                        $syncedCount++;
                    }
                });
        } finally {
            setPermissionsTeamId($previousTeamId);
        }

        if ($syncedCount > 0 && $this->command) {
            $this->command->info("Synced all permissions to {$syncedCount} company_admin role(s).");
        }
    }
}
