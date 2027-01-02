<?php

namespace App\Services;

use App\Contracts\CompanyWideSharedEntity;
use App\Contracts\FinalizableDocument;
use App\Contracts\FinalizableDocumentItem;
use App\Contracts\ImmutableLedgerRecord;
use App\Enums\Roles;
use App\Exceptions\DeletionException;
use App\Models\Attribute;
use App\Models\Brand;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\InvoiceExtraItemPreset;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\SaleInvoice;
use App\Models\SaleInvoiceItem;
use App\Models\SaleReturnInvoice;
use App\Models\SaleReturnInvoiceItem;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Deletion\DeletionCheckResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Stateless, Octane-safe domain service for safe record deletion and deactivation.
 *
 * Pre-validates all operational, financial, and authorization dependencies BEFORE
 * calling Eloquent `delete()` so Spatie Media physical files are never destroyed
 * when a delete must be blocked, and executes mutations inside database transactions
 * with pessimistic row locks (`lockForUpdate()`).
 */
class SafeDeletionService
{
    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * Evaluate whether the given record can be safely hard-deleted.
     */
    public function check(Model $record, ?User $actor = null): DeletionCheckResult
    {
        if (
            $this->isRecordOutsideActorScope($record, $actor) ||
            $this->canDeleteCompanyWideSharedEntity($record, $actor)
        ) {
            return DeletionCheckResult::blocked(
                entityType: $record->getTable(),
                blockers: ['unauthorized' => 1],
                canDeactivate: false,
            );
        }

        return match (true) {
            $record instanceof Store => $this->checkStore($record),
            $record instanceof User => $this->checkUser($record, $actor),
            $record instanceof Product => $this->checkProduct($record),
            $record instanceof ProductVariant => $this->checkProductVariant($record),
            $record instanceof UnitOfMeasure => $this->checkUnitOfMeasure($record),
            $record instanceof Customer => $this->checkCustomer($record),
            $record instanceof Vendor => $this->checkVendor($record),
            $record instanceof ProductCategory => $this->checkProductCategory($record),
            $record instanceof Brand => $this->checkBrand($record),
            $record instanceof Attribute => $this->checkAttribute($record),
            $record instanceof ShippingDestination => $this->checkShippingDestination($record),
            $record instanceof Role => $this->checkRole($record),
            $record instanceof FinalizableDocument => $this->checkFinancialDocument($record),
            $record instanceof FinalizableDocumentItem => $this->checkFinancialDocumentItem($record),
            $record instanceof ImmutableLedgerRecord => DeletionCheckResult::blocked(
                entityType: $record->getTable(),
                blockers: ['immutable_ledger' => 1],
                canDeactivate: false,
            ),
            $record instanceof InvoiceExtraItemPreset => DeletionCheckResult::allowed(
                entityType: 'invoice_extra_item_preset',
                canDeactivate: (bool) $record->is_active,
            ),
            default => DeletionCheckResult::allowed(
                entityType: $record->getTable(),
                canDeactivate: (bool) ($record->getAttribute('is_active') ?? false),
            ),
        };
    }

    /**
     * Safely delete a record inside a database transaction with pessimistic locking.
     *
     * @throws DeletionException|Throwable
     */
    public function delete(Model $record, ?User $actor = null): void
    {
        if ($this->isRecordOutsideActorScope($record, $actor)) {
            throw DeletionException::unauthorizedManagement();
        }

        DB::transaction(function () use ($record, $actor): void {
            $locked = $this->lockRecordForMutation($record);

            if (! $locked) {
                return;
            }

            if ($locked instanceof Product) {
                ProductVariant::query()
                    ->where('product_id', $locked->id)
                    ->lockForUpdate()
                    ->get(['id', 'quantity']);
            }

            if ($locked instanceof User && $locked->company_id !== null && $this->isCompanyAdminUser($locked)) {
                $this->lockCompanyAdminUsers((int) $locked->company_id);
            }

            $result = $this->check($locked, $actor);

            if (! $result->canDelete) {
                throw $this->buildDeletionExceptionFromResult($result);
            }

            $this->performPreDeleteCleanup($locked);

            try {
                $locked->delete();
            } catch (QueryException $e) {
                if ($this->isForeignKeyConstraintViolation($e)) {
                    $recheck = $this->check($locked, $actor);

                    if (! $recheck->canDelete) {
                        throw $this->buildDeletionExceptionFromResult($recheck);
                    }

                    throw DeletionException::blockedGeneric($this->supportsActiveFlag($locked) && (bool) $locked->getAttribute('is_active'));
                }

                throw $e;
            }
        }, 3);
    }

    /**
     * Safely deactivate an active record inside a database transaction.
     *
     * @throws DeletionException
     * @throws Throwable
     */
    public function deactivate(Model $record, ?User $actor = null): void
    {
        if ($this->isRecordOutsideActorScope($record, $actor)) {
            throw DeletionException::unauthorizedManagement();
        }

        DB::transaction(function () use ($record, $actor): void {
            $locked = $this->lockRecordForMutation($record);

            if (! $locked) {
                return;
            }

            if ($locked instanceof User) {
                $this->assertCanDeactivateUserLocked($locked, $actor);

                if ($locked->is_active) {
                    $locked->update(['is_active' => false]);
                }

                $this->revokeSessionsForUser((int) $locked->id);

                return;
            }

            if ($locked instanceof Store) {
                if ($actor?->isStoreLevel()) {
                    throw DeletionException::unauthorizedManagement();
                }

                $this->assertCanDeactivateStoreLocked($locked);

                if ($locked->is_active) {
                    $locked->update(['is_active' => false]);
                }

                $this->revokeSessionsForStore((int) $locked->id);

                return;
            }

            if ($this->isCompanyWideSharedEntity($locked) && $actor?->isStoreLevel()) {
                throw DeletionException::unauthorizedManagement();
            }

            if ($locked->getAttribute('store_id') !== null) {
                $this->assertStoreIsActive((int) $locked->getAttribute('store_id'));
            }

            if ($this->supportsActiveFlag($locked) && $locked->getAttribute('is_active')) {
                $locked->update(['is_active' => false]);
            }
        }, 3);
    }

    /**
     * Safely activate an inactive record inside a database transaction.
     *
     * @throws DeletionException
     * @throws Throwable
     */
    public function activate(Model $record, ?User $actor = null): void
    {
        if ($this->isRecordOutsideActorScope($record, $actor)) {
            throw DeletionException::unauthorizedManagement();
        }

        DB::transaction(function () use ($record, $actor): void {
            $locked = $this->lockRecordForMutation($record);

            if (! $locked) {
                return;
            }

            if ($locked instanceof User) {
                if ($actor !== null && ! $locked->isManageableBy($actor)) {
                    throw DeletionException::unauthorizedManagement();
                }

                if (! $locked->is_active) {
                    $locked->update(['is_active' => true]);
                }

                return;
            }

            if (($locked instanceof Store || $this->isCompanyWideSharedEntity($locked)) && $actor?->isStoreLevel()) {
                throw DeletionException::unauthorizedManagement();
            }

            if ($locked->getAttribute('store_id') !== null) {
                $this->assertStoreIsActive((int) $locked->getAttribute('store_id'));
            }

            if ($this->supportsActiveFlag($locked) && ! $locked->getAttribute('is_active')) {
                $locked->update(['is_active' => true]);
            }
        }, 3);
    }

    /**
     * Ensure the target store is active, acquiring a shared lock to serialize
     * against concurrent store deactivation.
     *
     * @throws DeletionException
     */
    public function assertStoreIsActive(int $storeId): void
    {
        if (! Store::query()->whereKey($storeId)->where('is_active', true)->sharedLock()->exists()) {
            throw DeletionException::inactiveStoreOperationNotAllowed();
        }
    }

    /**
     * Validate whether a Store can be deactivated (e.g., from EditStore::beforeSave()).
     *
     * @throws DeletionException
     */
    public function assertCanDeactivateStore(Store $store, ?User $actor = null): void
    {
        if ($actor?->isStoreLevel() || $this->isRecordOutsideActorScope($store, $actor)) {
            throw DeletionException::unauthorizedManagement();
        }

        $lockedStore = Store::query()->whereKey($store->id)->lockForUpdate()->first();

        if (! $lockedStore) {
            return;
        }

        $this->assertCanDeactivateStoreLocked($lockedStore);
    }

    /**
     * Validate whether a User can be deactivated (e.g., from EditUser::beforeSave()).
     *
     * @throws DeletionException
     */
    public function assertCanDeactivateUser(User $user, ?User $actor = null): void
    {
        if ($this->isRecordOutsideActorScope($user, $actor)) {
            throw DeletionException::unauthorizedManagement();
        }

        $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();

        if (! $lockedUser) {
            return;
        }

        $this->assertCanDeactivateUserLocked($lockedUser, $actor);
    }

    /**
     * Validate whether a User's role can be changed (prevents demoting the last active company_admin).
     *
     * @throws DeletionException
     */
    public function assertCanChangeUserRole(User $user, string $newRole, ?User $actor = null): void
    {
        if ($actor !== null && ! $user->isManageableBy($actor)) {
            throw DeletionException::unauthorizedManagement();
        }

        if ($newRole === Roles::COMPANY_ADMIN->value) {
            return;
        }

        if ($user->company_id === null || ! $user->is_active || ! $this->isCompanyAdminUser($user)) {
            return;
        }

        $this->lockCompanyAdminUsers((int) $user->company_id);

        if ($this->countActiveCompanyAdmins((int) $user->company_id, excludeUserId: (int) $user->id) === 0) {
            throw DeletionException::cannotDeactivateLastCompanyAdmin();
        }
    }

    /**
     * Immediately delete all active database sessions and clear remember-me token for a single user.
     */
    public function revokeSessionsForUser(int $userId): void
    {
        DB::table('users')
            ->where('id', $userId)
            ->update(['remember_token' => null]);

        if (config('session.driver') !== 'database') {
            return;
        }

        $connection = config('session.connection');
        $table = (string) config('session.table', 'sessions');

        DB::connection($connection)
            ->table($table)
            ->where('user_id', $userId)
            ->delete();
    }

    /**
     * Immediately delete all active database sessions and clear remember-me tokens for all store-level users of a store.
     */
    public function revokeSessionsForStore(int $storeId): void
    {
        $storeUserIds = User::query()
            ->where('store_id', $storeId)
            ->pluck('id');

        if ($storeUserIds->isEmpty()) {
            return;
        }

        DB::table('users')
            ->whereIn('id', $storeUserIds->all())
            ->update(['remember_token' => null]);

        if (config('session.driver') !== 'database') {
            return;
        }

        $connection = config('session.connection');
        $table = (string) config('session.table', 'sessions');

        DB::connection($connection)
            ->table($table)
            ->whereIn('user_id', $storeUserIds->all())
            ->delete();
    }

    /**
     * Check whether a model is one of the company-wide shared entities whose delete & active toggle
     * are restricted to Company-Level users only.
     */
    public function isCompanyWideSharedEntity(Model $record): bool
    {
        return $record instanceof CompanyWideSharedEntity;
    }

    // -------------------------------------------------------------------------
    // Entity-Specific Pre-Delete Checks
    // -------------------------------------------------------------------------

    private function checkStore(Store $store): DeletionCheckResult
    {
        $blockers = [
            'users' => User::query()->filterByStore($store->id)->count(),
            'products' => Product::query()->filterByStore($store->id)->count(),
            'product_variants' => ProductVariant::query()->filterByStore($store->id)->count(),
            'product_barcodes' => ProductBarcode::query()->filterByStore($store->id)->count(),
            'sale_invoices' => SaleInvoice::query()->filterByStore($store->id)->count(),
            'sale_return_invoices' => SaleReturnInvoice::query()->filterByStore($store->id)->count(),
            'purchase_invoices' => PurchaseInvoice::query()->filterByStore($store->id)->count(),
            'purchase_returns' => PurchaseReturn::query()->filterByStore($store->id)->count(),
            'cash_shifts' => CashShift::query()->filterByStore($store->id)->count(),
            'cash_movements' => CashMovement::query()->filterByStore($store->id)->count(),
            'inventory_movements' => InventoryMovement::query()->filterByStore($store->id)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('store', $blockers, canDeactivate: (bool) $store->is_active);
    }

    private function checkUser(User $user, ?User $actor): DeletionCheckResult
    {
        if ($actor !== null) {
            if ($user->id === $actor->id) {
                return DeletionCheckResult::blocked('user', ['self_account' => 1], canDeactivate: false);
            }

            if (! $user->isManageableBy($actor)) {
                return DeletionCheckResult::blocked('user', ['unauthorized' => 1], canDeactivate: false);
            }
        }

        $isLastAdmin = $user->company_id !== null
            && $user->is_active
            && $this->isCompanyAdminUser($user)
            && $this->countActiveCompanyAdmins((int) $user->company_id, excludeUserId: (int) $user->id) === 0;

        if ($isLastAdmin) {
            return DeletionCheckResult::blocked('user', ['last_company_admin' => 1], canDeactivate: false);
        }

        $blockers = [
            'cash_shifts' => CashShift::query()
                ->withoutGlobalScope('store')
                ->where(static fn (Builder $q) => $q->where('user_id', $user->id)->orWhere('closed_by', $user->id))
                ->count(),
            'cash_movements' => CashMovement::query()
                ->withoutGlobalScope('store')
                ->where('user_id', $user->id)
                ->count(),
            'inventory_movements' => InventoryMovement::query()
                ->withoutGlobalScope('store')
                ->where('user_id', $user->id)
                ->count(),
            'sale_invoices' => SaleInvoice::query()
                ->withoutGlobalScope('store')
                ->where(static fn (Builder $q) => $q->where('created_by', $user->id)->orWhere('finalized_by', $user->id))
                ->count(),
            'sale_return_invoices' => SaleReturnInvoice::query()
                ->withoutGlobalScope('store')
                ->where(static fn (Builder $q) => $q->where('created_by', $user->id)->orWhere('finalized_by', $user->id))
                ->count(),
            'purchase_invoices' => PurchaseInvoice::query()
                ->withoutGlobalScope('store')
                ->where(static fn (Builder $q) => $q->where('created_by', $user->id)->orWhere('finalized_by', $user->id))
                ->count(),
            'purchase_returns' => PurchaseReturn::query()
                ->withoutGlobalScope('store')
                ->where(static fn (Builder $q) => $q->where('created_by', $user->id)->orWhere('finalized_by', $user->id))
                ->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('user', $blockers, canDeactivate: (bool) $user->is_active);
    }

    private function checkProduct(Product $product): DeletionCheckResult
    {
        $variantIds = ProductVariant::query()
            ->where('product_id', $product->id)
            ->pluck('id');

        if ($variantIds->isEmpty()) {
            return DeletionCheckResult::allowed('product', canDeactivate: (bool) $product->is_active);
        }

        $blockers = [
            'non_zero_stock' => ProductVariant::query()
                ->whereIn('id', $variantIds)
                ->where('quantity', '!=', 0)
                ->count(),
            'sale_invoice_items' => SaleInvoiceItem::query()->whereIn('product_variant_id', $variantIds)->count(),
            'sale_return_invoice_items' => SaleReturnInvoiceItem::query()->whereIn('product_variant_id', $variantIds)->count(),
            'purchase_invoice_items' => PurchaseInvoiceItem::query()->whereIn('product_variant_id', $variantIds)->count(),
            'purchase_return_items' => PurchaseReturnItem::query()->whereIn('product_variant_id', $variantIds)->count(),
            'inventory_movements' => InventoryMovement::query()->whereIn('variant_id', $variantIds)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('product', $blockers, canDeactivate: (bool) $product->is_active);
    }

    private function checkProductVariant(ProductVariant $variant): DeletionCheckResult
    {
        $blockers = [
            'non_zero_stock' => round((float) $variant->quantity, 3) != 0.0 ? 1 : 0,
            'sale_invoice_items' => SaleInvoiceItem::query()->where('product_variant_id', $variant->id)->count(),
            'sale_return_invoice_items' => SaleReturnInvoiceItem::query()->where('product_variant_id', $variant->id)->count(),
            'purchase_invoice_items' => PurchaseInvoiceItem::query()->where('product_variant_id', $variant->id)->count(),
            'purchase_return_items' => PurchaseReturnItem::query()->where('product_variant_id', $variant->id)->count(),
            'inventory_movements' => InventoryMovement::query()->where('variant_id', $variant->id)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('product_variant', $blockers, canDeactivate: (bool) $variant->is_active);
    }

    private function checkUnitOfMeasure(UnitOfMeasure $uom): DeletionCheckResult
    {
        $blockers = [
            'product_variants' => ProductVariant::query()
                ->withoutGlobalScope('store')
                ->where('uom_id', $uom->id)
                ->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('unit_of_measure', $blockers, canDeactivate: false);
    }

    private function checkCustomer(Customer $customer): DeletionCheckResult
    {
        $blockers = [
            'sale_invoices' => SaleInvoice::query()->where('customer_id', $customer->id)->count(),
            'sale_return_invoices' => SaleReturnInvoice::query()->where('customer_id', $customer->id)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('customer', $blockers, canDeactivate: (bool) $customer->is_active);
    }

    private function checkVendor(Vendor $vendor): DeletionCheckResult
    {
        $blockers = [
            'purchase_invoices' => PurchaseInvoice::query()->where('vendor_id', $vendor->id)->count(),
            'purchase_returns' => PurchaseReturn::query()->where('vendor_id', $vendor->id)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('vendor', $blockers, canDeactivate: (bool) $vendor->is_active);
    }

    private function checkProductCategory(ProductCategory $category): DeletionCheckResult
    {
        $blockers = [
            'products' => Product::query()->withoutGlobalScope('store')->where('category_id', $category->id)->count(),
            'child_categories' => ProductCategory::query()->withoutGlobalScope('store')->where('parent_id', $category->id)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('product_category', $blockers, canDeactivate: (bool) $category->is_active);
    }

    private function checkBrand(Brand $brand): DeletionCheckResult
    {
        $blockers = [
            'products' => Product::query()->where('brand_id', $brand->id)->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('brand', $blockers, canDeactivate: (bool) $brand->is_active);
    }

    private function checkAttribute(Attribute $attribute): DeletionCheckResult
    {
        $blockers = [
            'variant_attributes' => DB::table('variant_attribute_value')
                ->join('attribute_values', 'attribute_values.id', '=', 'variant_attribute_value.attribute_value_id')
                ->where('attribute_values.attribute_id', $attribute->id)
                ->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('attribute', $blockers, canDeactivate: false);
    }

    private function checkShippingDestination(ShippingDestination $destination): DeletionCheckResult
    {
        $blockers = [
            'sale_invoices' => SaleInvoice::query()
                ->withoutGlobalScope('store')
                ->where('shipping_destination_id', $destination->id)
                ->count(),
        ];

        return DeletionCheckResult::fromDependencyCounts('shipping_destination', $blockers, canDeactivate: (bool) $destination->is_active);
    }

    private function checkRole(Role $role): DeletionCheckResult
    {
        if (is_standard_role($role->name)) {
            return DeletionCheckResult::blocked('role', ['standard_role' => 1], canDeactivate: false);
        }

        $pivotTable = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $teamKey = (string) config('permission.column_names.team_foreign_key', 'company_id');

        $assignedUsersCount = DB::table($pivotTable)
            ->where('role_id', $role->id)
            ->when(
                $role->getAttribute($teamKey) !== null,
                static fn ($query) => $query->where($teamKey, $role->getAttribute($teamKey))
            )
            ->count();

        return DeletionCheckResult::fromDependencyCounts('role', ['assigned_users' => $assignedUsersCount], canDeactivate: false);
    }

    private function checkFinancialDocument(FinalizableDocument & Model $document): DeletionCheckResult
    {
        if (! $document->isDraft()) {
            return DeletionCheckResult::blocked(
                entityType: $document->getTable(),
                blockers: ['finalized_document' => 1],
                canDeactivate: false,
            );
        }

        return DeletionCheckResult::allowed(
            entityType: $document->getTable(),
            canDeactivate: false,
        );
    }

    private function checkFinancialDocumentItem(FinalizableDocumentItem & Model $item): DeletionCheckResult
    {
        /** @var FinalizableDocument|null $parent */
        $parent = $item->parentDocument()->first();

        if (! $parent) {
            return DeletionCheckResult::blocked(
                entityType: $item->getTable(),
                blockers: ['unauthorized' => 1],
                canDeactivate: false,
            );
        }

        if ($parent->isFinalized()) {
            return DeletionCheckResult::blocked(
                entityType: $item->getTable(),
                blockers: ['finalized_document' => 1],
                canDeactivate: false,
            );
        }

        return DeletionCheckResult::allowed(
            entityType: $item->getTable(),
            canDeactivate: false,
        );
    }

    // -------------------------------------------------------------------------
    // Internal Helpers (Locking, Guards, Cleanup)
    // -------------------------------------------------------------------------

    private function lockRecordForMutation(Model $record): ?Model
    {
        return $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();
    }

    private function performPreDeleteCleanup(Model $record): void
    {
        if ($record instanceof Store) {
            // Delete child ProductCategory models via Eloquent so Spatie Media 'image' files are purged cleanly
            // instead of being orphaned on disk by MySQL ON DELETE CASCADE.
            ProductCategory::query()
                ->where('store_id', $record->id)
                ->get()
                ->each->delete();

            return;
        }

        if ($record instanceof User) {
            $this->revokeSessionsForUser((int) $record->id);

            DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $record->id)
                ->delete();

            $rolesTable = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
            $permissionsTable = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');

            DB::table($rolesTable)
                ->where('model_type', User::class)
                ->where('model_id', $record->id)
                ->delete();

            DB::table($permissionsTable)
                ->where('model_type', User::class)
                ->where('model_id', $record->id)
                ->delete();
        }
    }

    /**
     * @throws DeletionException
     */
    private function assertCanDeactivateUserLocked(User $user, ?User $actor): void
    {
        if ($actor !== null) {
            if ($user->id === $actor->id) {
                throw DeletionException::cannotDeactivateSelf();
            }

            if (! $user->isManageableBy($actor)) {
                throw DeletionException::unauthorizedManagement();
            }
        }

        $openShiftsCount = CashShift::query()
            ->withoutGlobalScope('store')
            ->where('user_id', $user->id)
            ->open()
            ->lockForUpdate()
            ->count();

        if ($openShiftsCount > 0) {
            throw DeletionException::cannotDeactivateWithOpenShift($openShiftsCount);
        }

        if ($user->company_id !== null && $user->is_active && $this->isCompanyAdminUser($user)) {
            $this->lockCompanyAdminUsers((int) $user->company_id);

            if ($this->countActiveCompanyAdmins((int) $user->company_id, excludeUserId: (int) $user->id) === 0) {
                throw DeletionException::cannotDeactivateLastCompanyAdmin();
            }
        }
    }

    /**
     * @throws DeletionException
     */
    private function assertCanDeactivateStoreLocked(Store $store): void
    {
        $openShiftsCount = CashShift::query()
            ->where('store_id', $store->id)
            ->open()
            ->lockForUpdate()
            ->count();

        if ($openShiftsCount > 0) {
            throw DeletionException::cannotDeactivateWithOpenShift($openShiftsCount);
        }
    }

    /**
     * Intentionally queries `$user->roles()` directly against the database instead of
     * `$user->isCompanyAdmin()` (`hasRole()`) to avoid stale in-memory cached relations
     * inside deletion, deactivation, and role-change guards.
     */
    private function isCompanyAdminUser(User $user): bool
    {
        if ($user->company_id === null) {
            return false;
        }

        return $user->roles()
            ->where('name', Roles::COMPANY_ADMIN->value)
            ->exists();
    }

    private function lockCompanyAdminUsers(int $companyId): void
    {
        User::query()
            ->where('company_id', $companyId)
            ->whereHas('roles', static fn (Builder $query) => $query->where('name', Roles::COMPANY_ADMIN->value))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    private function countActiveCompanyAdmins(int $companyId, ?int $excludeUserId = null): int
    {
        return User::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereHas('roles', static fn (Builder $query) => $query->where('name', Roles::COMPANY_ADMIN->value))
            ->when(
                $excludeUserId !== null,
                static fn (Builder $query) => $query->whereKeyNot($excludeUserId)
            )
            ->count();
    }

    private function buildDeletionExceptionFromResult(DeletionCheckResult $result): DeletionException
    {
        if ($result->hasBlocker('unauthorized')) {
            return DeletionException::unauthorizedManagement();
        }

        if ($result->hasBlocker('self_account')) {
            return DeletionException::cannotDeleteSelf();
        }

        if ($result->hasBlocker('last_company_admin')) {
            return DeletionException::cannotDeleteLastCompanyAdmin();
        }

        if ($result->hasBlocker('standard_role')) {
            return DeletionException::cannotDeleteStandardRole();
        }

        if ($result->hasBlocker('finalized_document')) {
            return DeletionException::cannotDeleteFinalizedDocument();
        }

        if ($result->hasBlocker('immutable_ledger')) {
            return DeletionException::immutableLedgerRecord();
        }

        return DeletionException::blockedByDependencies($result);
    }

    private function isForeignKeyConstraintViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1451;
    }

    private function isRecordOutsideActorScope(Model $record, ?User $actor): bool
    {
        if ($actor === null || $actor->isSuperAdmin()) {
            return false;
        }

        if ($record instanceof FinalizableDocumentItem) {
            $parent = $record->parentDocument()->first();

            return ! ($parent instanceof Model) || $this->isRecordOutsideActorScope($parent, $actor);
        }

        $attributes = $record->getAttributes();

        if (array_key_exists('company_id', $attributes)) {
            $recordCompanyId = $attributes['company_id'];

            if ($recordCompanyId === null || (int) $recordCompanyId !== (int) $actor->company_id) {
                return true;
            }
        }

        if ($actor->isStoreLevel() && array_key_exists('store_id', $attributes)) {
            $recordStoreId = $attributes['store_id'];

            if ($recordStoreId === null || (int) $recordStoreId !== (int) $actor->store_id) {
                return true;
            }
        }

        return false;
    }

    private function supportsActiveFlag(Model $record): bool
    {
        return array_key_exists('is_active', $record->getAttributes())
            || in_array('is_active', $record->getFillable(), true);
    }

    private function canDeleteCompanyWideSharedEntity(Model $record, ?User $actor): bool
    {
        return $actor?->isStoreLevel() &&
            (
                $this->isCompanyWideSharedEntity($record)
                || $record instanceof Store
                || $record instanceof Role
            );

    }
}
