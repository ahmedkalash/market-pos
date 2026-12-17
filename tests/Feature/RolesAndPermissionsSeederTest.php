<?php

namespace Tests\Feature;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\Roles;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RolesAndPermissionsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_syncs_all_permissions_to_existing_company_admin_roles_without_overwriting_other_roles(): void
    {
        // Seed initial baseline permissions (simulating an older DB state missing access_pos)
        $this->seed(RolesAndPermissionsSeeder::class);

        $companyA = Company::factory()->create(['is_active' => true]);
        $companyB = Company::factory()->create(['is_active' => true]);

        setPermissionsTeamId($companyA->id);
        $adminRoleA = Role::create([
            'name' => Roles::COMPANY_ADMIN->value,
            'guard_name' => 'web',
            'company_id' => $companyA->id,
        ]);
        $adminRoleA->syncPermissions(['company_dashboard']);

        $cashierRoleA = Role::create([
            'name' => Roles::CASHIER->value,
            'guard_name' => 'web',
            'company_id' => $companyA->id,
        ]);
        // Custom permission selection intentionally excluding create_customer and access_pos
        $cashierRoleA->syncPermissions(['create_sale_invoice', 'finalize_sale_invoice']);

        setPermissionsTeamId($companyB->id);
        $adminRoleB = Role::create([
            'name' => Roles::COMPANY_ADMIN->value,
            'guard_name' => 'web',
            'company_id' => $companyB->id,
        ]);
        $adminRoleB->syncPermissions(['view_any_user']);

        // Simulate a newly added permission (access_pos) not yet in DB before re-running seeder
        Permission::where('name', 'access_pos')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /** @var User $adminUserA */
        $adminUserA = User::factory()->create(['company_id' => $companyA->id, 'store_id' => null]);
        setPermissionsTeamId($companyA->id);
        $adminUserA->assignRole(Roles::COMPANY_ADMIN->value);

        /** @var User $adminUserB */
        $adminUserB = User::factory()->create(['company_id' => $companyB->id, 'store_id' => null]);
        setPermissionsTeamId($companyB->id);
        $adminUserB->assignRole(Roles::COMPANY_ADMIN->value);

        // Keep track of caller team ID before seeding
        setPermissionsTeamId($companyA->id);

        $this->seed(RolesAndPermissionsSeeder::class);

        // Caller team ID must be preserved
        $this->assertSame($companyA->id, getPermissionsTeamId());

        $expectedPermissions = array_values(array_unique(Arr::flatten(config('company_permissions.permissions', []))));

        setPermissionsTeamId($companyA->id);
        $adminUserA->refresh();
        $this->assertTrue($adminUserA->can('access_pos'));
        $this->assertEqualsCanonicalizing($expectedPermissions, $adminRoleA->fresh()->permissions->pluck('name')->all());

        // Cashier custom edits must NOT be overwritten
        $this->assertEqualsCanonicalizing(
            ['create_sale_invoice', 'finalize_sale_invoice'],
            $cashierRoleA->fresh()->permissions->pluck('name')->all()
        );

        setPermissionsTeamId($companyB->id);
        $adminUserB->refresh();
        $this->assertTrue($adminUserB->can('access_pos'));
        $this->assertEqualsCanonicalizing($expectedPermissions, $adminRoleB->fresh()->permissions->pluck('name')->all());
    }

    public function test_seeder_prunes_stale_permissions_and_ignores_global_company_admin_roles(): void
    {
        Permission::create(['name' => 'obsolete_legacy_permission', 'guard_name' => 'web']);

        $globalRole = Role::create([
            'name' => Roles::COMPANY_ADMIN->value,
            'guard_name' => 'web',
            'company_id' => null,
        ]);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertDatabaseMissing('permissions', ['name' => 'obsolete_legacy_permission']);
        $this->assertCount(0, $globalRole->fresh()->permissions);
    }

    public function test_platform_company_and_plan_permissions_are_excluded_pruned_and_default_roles_sync_cleanly(): void
    {
        $removedPermissions = [
            'view_any_company',
            'view_company',
            'update_company',
            'view_any_plan',
            'view_plan',
        ];

        $permissionsByModule = config('company_permissions.permissions', []);
        $flattenedPermissions = Arr::flatten($permissionsByModule);

        $this->assertArrayNotHasKey('Companies', $permissionsByModule);
        $this->assertArrayNotHasKey('Plans', $permissionsByModule);

        foreach ($removedPermissions as $removedPermission) {
            $this->assertNotContains($removedPermission, $flattenedPermissions);
        }

        $standardRolesConfig = config('company_standard_roles.roles', []);

        foreach ($standardRolesConfig as $roleName => $roleConfig) {
            $rolePermissions = $roleConfig['permissions'] ?? [];

            foreach ($rolePermissions as $permissionName) {
                $this->assertNotContains(
                    $permissionName,
                    $removedPermissions,
                    "Standard role [{$roleName}] must not reference removed permission [{$permissionName}]."
                );

                if ($permissionName !== 'ALL_COMPANY_PERMISSIONS') {
                    $this->assertContains(
                        $permissionName,
                        $flattenedPermissions,
                        "Standard role [{$roleName}] references undefined permission [{$permissionName}]."
                    );
                }
            }
        }

        // Simulate a legacy DB state where those 5 platform permissions existed and were attached to tenant roles
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach ($removedPermissions as $removedPermission) {
            Permission::create(['name' => $removedPermission, 'guard_name' => 'web']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $legacyCompany = Company::factory()->create(['is_active' => true]);
        setPermissionsTeamId($legacyCompany->id);

        $legacyAdminRole = Role::create([
            'name' => Roles::COMPANY_ADMIN->value,
            'guard_name' => 'web',
            'company_id' => $legacyCompany->id,
        ]);
        $legacyAdminRole->syncPermissions(array_merge($flattenedPermissions, $removedPermissions));

        $legacyManagerRole = Role::create([
            'name' => Roles::STORE_MANAGER->value,
            'guard_name' => 'web',
            'company_id' => $legacyCompany->id,
        ]);
        $legacyManagerRole->syncPermissions(['access_pos', 'update_company', 'view_company']);

        $legacyAccountantRole = Role::create([
            'name' => Roles::ACCOUNTANT->value,
            'guard_name' => 'web',
            'company_id' => $legacyCompany->id,
        ]);
        $legacyAccountantRole->syncPermissions(['company_dashboard', 'view_any_company', 'view_plan', 'view_any_plan']);

        $this->seed(RolesAndPermissionsSeeder::class);

        foreach ($removedPermissions as $removedPermission) {
            $this->assertDatabaseMissing('permissions', ['name' => $removedPermission]);
        }

        foreach ([$legacyAdminRole, $legacyManagerRole, $legacyAccountantRole] as $role) {
            $assignedNames = $role->fresh()->permissions->pluck('name')->all();

            foreach ($removedPermissions as $removedPermission) {
                $this->assertNotContains($removedPermission, $assignedNames);
            }
        }

        $this->assertContains('access_pos', $legacyManagerRole->fresh()->permissions->pluck('name')->all());
        $this->assertContains('company_dashboard', $legacyAccountantRole->fresh()->permissions->pluck('name')->all());

        // Verify creating default roles for a brand-new company succeeds cleanly without PermissionDoesNotExist
        $newCompany = Company::factory()->create(['is_active' => true]);
        setPermissionsTeamId($newCompany->id);

        (new CreateDefaultCompanyRolesAction)->execute($newCompany);

        $expectedStandardRoles = [
            Roles::COMPANY_ADMIN->value,
            Roles::STORE_MANAGER->value,
            Roles::CASHIER->value,
            Roles::STOCK_CLERK->value,
            Roles::ACCOUNTANT->value,
        ];

        foreach ($expectedStandardRoles as $expectedRoleName) {
            $createdRole = Role::query()
                ->where('company_id', $newCompany->id)
                ->where('name', $expectedRoleName)
                ->where('guard_name', 'web')
                ->first();

            $this->assertNotNull($createdRole, "Expected standard role [{$expectedRoleName}] was not created.");

            $createdRolePermissions = $createdRole->permissions->pluck('name')->all();

            foreach ($removedPermissions as $removedPermission) {
                $this->assertNotContains($removedPermission, $createdRolePermissions);
            }
        }
    }
}
