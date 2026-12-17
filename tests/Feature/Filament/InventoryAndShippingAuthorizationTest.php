<?php

namespace Tests\Feature\Filament;

use App\Actions\CreateDefaultCompanyRolesAction;
use App\Enums\Roles;
use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\InventoryMovements\InventoryMovementResource;
use App\Filament\Resources\ShippingDestinations\Pages\ManageShippingDestinations;
use App\Filament\Resources\ShippingDestinations\ShippingDestinationResource;
use App\Models\Company;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InventoryAndShippingAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Store $store;

    protected User $admin;

    protected User $manager;

    protected User $cashier;

    protected User $stockClerk;

    protected User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->company = Company::factory()->create(['is_active' => true]);
        app(CreateDefaultCompanyRolesAction::class)->execute($this->company);
        setPermissionsTeamId($this->company->id);

        $this->store = Store::factory()->create(['company_id' => $this->company->id, 'is_active' => true]);

        $this->admin = User::factory()->create(['company_id' => $this->company->id, 'store_id' => null, 'is_active' => true]);
        $this->admin->assignRole(Roles::COMPANY_ADMIN->value);

        $this->manager = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id, 'is_active' => true]);
        $this->manager->assignRole(Roles::STORE_MANAGER->value);

        $this->cashier = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id, 'is_active' => true]);
        $this->cashier->assignRole(Roles::CASHIER->value);

        $this->stockClerk = User::factory()->create(['company_id' => $this->company->id, 'store_id' => $this->store->id, 'is_active' => true]);
        $this->stockClerk->assignRole(Roles::STOCK_CLERK->value);

        $this->accountant = User::factory()->create(['company_id' => $this->company->id, 'store_id' => null, 'is_active' => true]);
        $this->accountant->assignRole(Roles::ACCOUNTANT->value);
    }

    public function test_inventory_movement_resource_enforces_view_inventory_movement_permission(): void
    {
        // Cashier lacks view_inventory_movement -> 403 Forbidden
        $this->actingAs($this->cashier);
        $this->get(InventoryMovementResource::getUrl('index'))->assertForbidden();

        // Accountant lacks view_inventory_movement -> 403 Forbidden
        $this->actingAs($this->accountant);
        $this->get(InventoryMovementResource::getUrl('index'))->assertForbidden();

        // Stock Clerk, Store Manager, and Company Admin have view_inventory_movement -> 200 OK
        foreach ([$this->stockClerk, $this->manager, $this->admin] as $authorizedUser) {
            $this->actingAs($authorizedUser);
            $this->get(InventoryMovementResource::getUrl('index'))->assertSuccessful();
        }

        // Revoking view_inventory_movement from Stock Clerk role immediately revokes access
        $stockClerkRole = Role::where('name', Roles::STOCK_CLERK->value)
            ->where('company_id', $this->company->id)
            ->firstOrFail();
        $stockClerkRole->revokePermissionTo('view_inventory_movement');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->stockClerk->fresh());
        $this->get(InventoryMovementResource::getUrl('index'))->assertForbidden();
    }

    public function test_shipping_destination_resource_blocks_unauthorized_roles_and_allows_manager_and_admin(): void
    {
        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Nasr City Zone',
            'cost' => 25.00,
        ]);

        foreach ([$this->cashier, $this->stockClerk, $this->accountant] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser);
            $this->get(ShippingDestinationResource::getUrl('index'))->assertForbidden();
            $this->assertFalse(ShippingDestinationResource::canViewAny());
            $this->assertFalse(ShippingDestinationResource::canCreate());
            $this->assertFalse(ShippingDestinationResource::canEdit($destination));
            $this->assertFalse(ShippingDestinationResource::canDelete($destination));
            $this->assertFalse(ShippingDestinationResource::canDeleteAny());
        }

        // Store Manager has all shipping destination permissions
        $this->actingAs($this->manager);
        $this->get(ShippingDestinationResource::getUrl('index'))->assertSuccessful();
        $this->assertTrue(ShippingDestinationResource::canViewAny());
        $this->assertTrue(ShippingDestinationResource::canCreate());
        $this->assertTrue(ShippingDestinationResource::canEdit($destination));
        $this->assertTrue(ShippingDestinationResource::canDelete($destination));
        $this->assertTrue(ShippingDestinationResource::canDeleteAny());

        Livewire::test(ManageShippingDestinations::class)
            ->assertCanSeeTableRecords([$destination]);

        // Company Admin has all permissions automatically
        $this->actingAs($this->admin);
        $this->get(ShippingDestinationResource::getUrl('index'))->assertSuccessful();
    }

    public function test_shipping_destination_resource_respects_view_only_permission(): void
    {
        $destination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Zamalek Zone',
            'cost' => 30.00,
        ]);

        setPermissionsTeamId($this->company->id);
        $viewerRole = Role::create([
            'name' => 'shipping_viewer',
            'company_id' => $this->company->id,
            'guard_name' => 'web',
        ]);
        $viewerRole->syncPermissions(['view_any_shipping_destination']);

        $viewer = User::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'is_active' => true,
        ]);
        $viewer->assignRole($viewerRole);

        $this->actingAs($viewer);

        $this->get(ShippingDestinationResource::getUrl('index'))->assertSuccessful();
        Livewire::test(ManageShippingDestinations::class)
            ->assertCanSeeTableRecords([$destination]);

        $this->assertFalse(ShippingDestinationResource::canCreate());
        $this->assertFalse(ShippingDestinationResource::canEdit($destination));
        $this->assertFalse(ShippingDestinationResource::canDelete($destination));
        $this->assertFalse(ShippingDestinationResource::canDeleteAny());
    }

    public function test_pos_create_shipping_destination_rpc_and_ui_enforce_create_shipping_destination_permission(): void
    {
        $existingDestination = ShippingDestination::factory()->create([
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Heliopolis',
            'cost' => 30.00,
            'is_active' => true,
        ]);

        // Cashier without create_shipping_destination still sees existing destinations but cannot create new ones
        $this->actingAs($this->cashier);

        Livewire::test(PosTerminal::class)
            ->assertCount('shippingDestinationList', 1)
            ->assertDontSee(__('pos.create_shipping_destination'))
            ->call('createShippingDestination', [
                'name' => 'Unauthorized Zone',
                'cost' => '40',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === false && $res['message'] === __('pos.unauthorized_action'));

        $this->assertDatabaseMissing('shipping_destinations', ['name' => 'Unauthorized Zone']);
        $this->assertDatabaseHas('shipping_destinations', ['id' => $existingDestination->id]);

        // Store Manager with create_shipping_destination sees form and can create via RPC
        $this->actingAs($this->manager);

        Livewire::test(PosTerminal::class)
            ->assertSee(__('pos.create_shipping_destination'))
            ->call('createShippingDestination', [
                'name' => 'Maadi Express',
                'cost' => '45',
            ])
            ->assertReturned(fn (array $res): bool => $res['success'] === true && ($res['data']['name'] ?? null) === 'Maadi Express');

        $this->assertDatabaseHas('shipping_destinations', [
            'company_id' => $this->company->id,
            'store_id' => $this->store->id,
            'name' => 'Maadi Express',
        ]);
    }
}
