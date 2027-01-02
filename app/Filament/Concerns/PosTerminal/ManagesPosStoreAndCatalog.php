<?php

namespace App\Filament\Concerns\PosTerminal;

use App\DTOs\Pos\PosProductVariantDTO;
use App\Enums\BarcodeScanStatus;
use App\Enums\PaymentMethod;
use App\Enums\SoundType;
use App\Filament\Pages\PosTerminal;
use App\Models\Customer;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SaleInvoice;
use App\Models\ShippingDestination;
use App\Models\Store;
use App\Services\BarcodeLookupService;
use App\Services\LocaleService;
use App\Support\ActiveStoreGuard;
use App\Support\RpcResponse;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/** @mixin PosTerminal */
trait ManagesPosStoreAndCatalog
{
    public string $search = '';

    public ?int $categoryId = null;

    #[Locked]
    public ?int $storeId = null;

    #[Locked]
    public string $storeName = '';

    #[Locked]
    public string $currencySymbol = '';

    #[Locked]
    public array $storeList = [];

    #[Locked]
    public array $categoryList = [];

    #[Locked]
    public array $customerList = [];

    #[Locked]
    public array $shippingDestinationList = [];

    #[Locked]
    public array $paymentMethodList = [];

    #[Locked]
    public ?int $perPage = 10;

    /**
     * Switch the active POS interface language and reload the terminal in the chosen locale.
     */
    public function switchLocale(string $locale): void
    {
        if (! is_bilingual_enabled() || ! static::canAccess()) {
            return;
        }

        app(LocaleService::class)->setCurrentLocale($locale);
        LanguageSwitch::switchLocale(LocaleService::getCurrentLocale());

        $this->redirect(static::getUrl(), navigate: false);
    }

    /**
     * Switch active store context for company-level users.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Pure context and authorization query.
     */
    public function changeStore(int $newStoreId): void
    {
        if (! static::canAccess() || ! $this->user->isCompanyLevel()) {
            return; // Unauthorized or store-level users cannot switch stores
        }

        $this->runPosAction(
            logLabel: 'POS Change Store',
            failureTitle: __('pos.store_switch_failed'),
            callback: function () use ($newStoreId): void {
                // Tenant boundary validation: Ensure the store belongs to the user's company and is active
                if (! ActiveStoreGuard::isStoreActive($newStoreId)) {
                    Notification::make()
                        ->danger()
                        ->title(__('pos.store_not_found'))
                        ->send();

                    $this->dispatchSound(SoundType::Error);

                    return;
                }

                session()->put($this->selectedStoreSessionKey(), $newStoreId);

                $this->redirect(static::getUrl(), navigate: false);
            },
            requireStore: false,
            context: ['new_store_id' => $newStoreId],
        );
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingCategoryId(): void
    {
        $this->resetPage();
    }

    /**
     * Look up an exact barcode for immediate cart addition from a USB scanner or keyboard Enter.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Executes an exact B-Tree lookup on `product_barcodes.barcode`.
     * - **Notifications:** Intentionally omits Filament toast spam so high-speed consecutive scans
     *   render through the inline `aria-live` status strip and audio engine.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @return array<string, mixed>
     */
    public function scanBarcode(string $barcode): array
    {
        $service = BarcodeLookupService::make();
        $normalized = $service->normalize($barcode);

        return $this->runPosRpc(
            logLabel: 'POS Scan Barcode',
            permissions: ['access_pos'],
            callback: function () use ($service, $normalized): array {
                $validator = validator(
                    ['barcode' => $normalized],
                    ['barcode' => ['required', 'string', 'max:255']],
                    ['barcode.required' => __('pos.barcode_empty')]
                );

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $result = $service->lookup($normalized, (int) $this->storeId);

                return match ($result->status) {
                    BarcodeScanStatus::Found => RpcResponse::success(data: [
                        'status' => BarcodeScanStatus::Found->value,
                        'barcode' => $result->barcode,
                        'product' => PosProductVariantDTO::fromModel($result->variant)->toArray(),
                    ]),
                    BarcodeScanStatus::OutOfStock => RpcResponse::error(
                        message: __('pos.barcode_out_of_stock', ['name' => $result->productName()]),
                        data: [
                            'status' => BarcodeScanStatus::OutOfStock->value,
                            'barcode' => $result->barcode,
                            'product_name' => $result->productName(),
                            'stock' => $result->stock(),
                        ]
                    ),
                    BarcodeScanStatus::Inactive => RpcResponse::error(
                        message: __('pos.barcode_product_inactive', ['name' => $result->productName()]),
                        data: [
                            'status' => BarcodeScanStatus::Inactive->value,
                            'barcode' => $result->barcode,
                            'product_name' => $result->productName(),
                        ]
                    ),
                    BarcodeScanStatus::NotFound => RpcResponse::error(
                        message: __('pos.barcode_not_found', ['barcode' => $result->barcode]),
                        data: [
                            'status' => BarcodeScanStatus::NotFound->value,
                            'barcode' => $result->barcode,
                        ]
                    ),
                };
            },
            context: ['barcode' => $normalized],
        );
    }

    /**
     * Create a new shipping destination for the active store via RPC.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **State Isolation:** Public component property (`$this->shippingDestinationList`) is only
     *   mutated after the database transaction successfully commits.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createShippingDestination(array $data): array
    {
        return $this->runPosRpc(
            logLabel: 'POS Create Shipping Destination',
            permissions: ['create_shipping_destination'],
            callback: function () use ($data): array {
                $validator = validator(
                    array_merge($data, ['store_id' => $this->storeId]),
                    [
                        'store_id' => ['required', 'integer', Rule::exists('stores', 'id')->where('company_id', $this->user->company_id)->where('is_active', true)],
                        'name' => ['required', 'string', 'max:255'],
                        'cost' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
                    ],
                    [
                        'store_id.required' => __('pos.select_store_first'),
                        'store_id.exists' => __('pos.store_not_found'),
                        'name.required' => __('pos.destination_name_required'),
                        'cost.required' => __('pos.cost_required'),
                        'cost.numeric' => __('pos.cost_must_be_number'),
                        'cost.min' => __('pos.cost_must_be_positive'),
                    ]
                );

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $validated = $this->sanitizeValidatedInput($validator->validated());

                $result = DB::transaction(function () use ($validated): array {
                    $destination = ShippingDestination::create([
                        'company_id' => $this->user->company_id,
                        'store_id' => $validated['store_id'],
                        'name' => $validated['name'],
                        'cost' => (float) $validated['cost'],
                        'is_active' => true,
                    ]);

                    return [
                        'id' => $destination->id,
                        'name' => $destination->name,
                        'cost' => (float) $destination->cost,
                    ];
                });

                $this->shippingDestinationList[] = $result;

                Notification::make()
                    ->title(__('pos.destination_created_successfully'))
                    ->success()
                    ->send();

                return RpcResponse::success(data: $result);
            },
            requireStore: true,
        );
    }

    /**
     * Create a new customer for the active company via RPC.
     *
     * ### Transaction Boundary: Self-Contained (Boundary: `self`)
     * - **Manages Transaction:** Yes (`DB::transaction`).
     * - **State Isolation:** Public component property (`$this->customerList`) is only
     *   mutated after the database transaction successfully commits.
     * - **Return:** Standardized RpcResponse envelope.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createCustomer(array $data): array
    {
        return $this->runPosRpc(
            logLabel: 'POS Create Customer',
            permissions: ['create_customer'],
            callback: function () use ($data): array {
                $validator = validator($data, [
                    'name' => ['required', 'string', 'max:255'],
                    'phone' => ['nullable', 'string', 'max:255'],
                    'email' => ['nullable', 'email', 'max:255'],
                    'address' => ['nullable', 'string', 'max:65535'],
                ]);

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $validated = $this->sanitizeValidatedInput($validator->validated());

                $result = DB::transaction(function () use ($validated): array {
                    $customer = Customer::create([
                        'company_id' => $this->user->company_id,
                        'name' => $validated['name'],
                        'phone' => $validated['phone'] ?? null,
                        'email' => $validated['email'] ?? null,
                        'address' => $validated['address'] ?? null,
                        'is_active' => true,
                    ]);

                    return [
                        'id' => $customer->id,
                        'name' => $customer->name,
                        'phone' => $customer->phone,
                        'email' => $customer->email,
                        'address' => $customer->address,
                    ];
                });

                $this->customerList[] = $result;

                Notification::make()
                    ->title(__('pos.customer_created_successfully'))
                    ->success()
                    ->send();

                return RpcResponse::success(data: $result);
            },
            requireStore: false,
        );
    }

    private function selectedStoreSessionKey(): string
    {
        return $this->user->posActiveStoreSessionKey();
    }

    private function resolvePersistedStoreId(): ?int
    {
        if (! $this->user->isCompanyLevel()) {
            return null;
        }

        $sessionKey = $this->selectedStoreSessionKey();
        $candidateStoreId = (int) session($sessionKey, 0);

        if ($candidateStoreId <= 0) {
            return null;
        }

        if (! ActiveStoreGuard::isStoreActive($candidateStoreId)) {
            session()->forget($sessionKey);

            return null;
        }

        return $candidateStoreId;
    }

    /**
     * Populates all public reference-data properties from the database.
     * Called on mount() and after any action that changes the active store.
     */
    private function refreshStoreContext(?int $newStoreId = null): void
    {
        $this->resetPage();

        if ($this->user->isStoreLevel()) {
            $this->storeId = $this->user->store_id;
        } elseif ($this->user->isCompanyLevel() && $newStoreId !== null) {
            $this->storeId = $newStoreId;
        }

        $this->currencySymbol = $this->user->company?->currency_symbol ?? '$';

        $storesCollection = $this->stores();
        $this->storeList = $storesCollection->toArray();

        $activeStore = $this->storeId ? $storesCollection->firstWhere('id', $this->storeId) : null;

        // Clear storeId whenever the selected or assigned store is no longer active so downstream queries and RPC guards stay blocked.
        if ($this->storeId && ! $activeStore) {
            if ($this->user->isCompanyLevel()) {
                session()->forget($this->selectedStoreSessionKey());
            }

            $this->storeId = null;
        }

        // Auto-select the sole active store for Company-Level users when no store is selected yet.
        if ($this->user->isCompanyLevel() && ! $this->storeId && $storesCollection->count() === 1) {
            $activeStore = $storesCollection->first();
            $this->storeId = $activeStore['id'];
            session()->put($this->selectedStoreSessionKey(), $this->storeId);
        }

        $this->storeName = $activeStore ? $activeStore['name'] : __('pos.select_store');
        $this->requireOpenShift = (bool) ($activeStore['pos_require_open_shift'] ?? false);
        $this->backOfficeRequireOpenShift = (bool) ($activeStore['back_office_require_open_shift'] ?? false);

        $this->heldCartsCount = $this->storeId
            ? SaleInvoice::query()->filterByStore($this->storeId)->draft()->count()
            : 0;

        $this->refreshActiveShiftState();

        $this->categoryList = $this->productCategories()->toArray();
        $this->customerList = $this->customers()->toArray();
        $this->shippingDestinationList = $this->shippingDestinations()->toArray();
        $this->paymentMethodList = $this->paymentMethodList()->toArray();
    }

    /**
     * Fetch Categories
     */
    private function productCategories(): Collection | BaseCollection
    {
        if (! $this->storeId) {
            return collect();
        }

        return ProductCategory::query()
            ->active()
            ->filterByStore($this->storeId)
            ->get(['id', 'name_en', 'name_ar'])
            ->map(fn ($cat) => [
                'id' => $cat->id,
                'name' => $cat->name,
            ]);
    }

    /**
     * Fetch Shipping Destinations for active store
     */
    private function shippingDestinations(): BaseCollection
    {
        if (! $this->storeId) {
            return collect();
        }

        return ShippingDestination::query()
            ->active()
            ->where('store_id', $this->storeId)
            ->get(['id', 'name', 'cost']);
    }

    private function customers(): BaseCollection
    {
        return Customer::query()
            ->active()
            ->get(['id', 'name', 'phone']);
    }

    private function stores(): Collection | BaseCollection
    {
        $storesQuery = Store::query()->active();
        if ($this->user->isStoreLevel()) {
            $storesQuery->where('id', $this->user->store_id);
        }

        return $storesQuery->get(['id', 'name_en', 'name_ar', 'pos_require_open_shift', 'back_office_require_open_shift'])
            ->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'pos_require_open_shift' => (bool) $s->pos_require_open_shift,
                'back_office_require_open_shift' => (bool) $s->back_office_require_open_shift,
            ]);
    }

    private function paginatedVariants()
    {
        if (! $this->storeId) {
            return new LengthAwarePaginator([], 0, $this->perPage ?? 10);
        }

        // Fetch Products (Variants) with Server-Side Pagination
        $isSearching = filled($this->search);

        $variantsQuery = ProductVariant::query()
            ->with(['product', 'store', 'barcodes', 'unitOfMeasure']);

        // Keep default catalog browsing clean (active only), but surface inactive
        // variants/products when actively searching so cashiers see an Inactive card
        // instead of an unexplained empty result.
        if (! $isSearching) {
            $variantsQuery->effectivelyActive();
        }

        $variantsQuery->filterByStore($this->storeId);

        if ($this->categoryId) {
            $variantsQuery->filterByCategory($this->categoryId);
        }

        if ($isSearching) {
            $variantsQuery->fullNameSearch(trim($this->search));
        }

        return $variantsQuery->paginate($this->perPage ?? 10);
    }

    private function paymentMethodList(): BaseCollection
    {
        return collect(PaymentMethod::cases())->map(fn ($pm) => [
            'value' => $pm->value,
            'label' => $pm->getLabel(),
        ]);
    }
}
