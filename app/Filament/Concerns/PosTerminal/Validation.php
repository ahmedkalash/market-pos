<?php

namespace App\Filament\Concerns\PosTerminal;

use App\Enums\DiscountType;
use App\Enums\ExtraItemActionType;
use App\Enums\PaymentMethod;
use App\Enums\PriceType;
use App\Filament\Pages\PosTerminal;
use App\Models\ProductVariant;
use App\Services\UnitOfMeasureService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** @mixin PosTerminal */
trait Validation
{
    /**
     * Trim validated string inputs and convert blank strings to null.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function sanitizeValidatedInput(array $validated): array
    {
        return array_map(
            fn (mixed $value): mixed => is_string($value) ? (blank($value) ? null : trim($value)) : $value,
            $validated
        );
    }

    /**
     * Validate the cart and checkout metadata payload before DTO transformation.
     *
     * ### Transaction Boundary: None (Read-Only)
     * - **Manages Transaction:** No. Pure validation helper.
     *
     * @param  array<int, mixed>  $cartData
     * @param  array<string, mixed>  $metaData
     *
     * @throws ValidationException
     */
    protected function validateCheckoutPayload(array $cartData, array $metaData): void
    {
        $companyId = (int) $this->user->company_id;
        $storeId = (int) ($this->user->isStoreLevel() ? $this->user->store_id : $this->storeId);

        validator(
            [
                'cart' => $cartData,
                'meta' => $metaData,
            ],
            [
                'cart' => ['required', 'array', 'min:1'],
                'cart.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->where('company_id', $companyId)->where('store_id', $storeId)],
                'cart.*.qty' => ['required', 'numeric', 'gt:0'],
                'cart.*.price_type' => ['required', Rule::enum(PriceType::class)],
                'cart.*.discount_amount' => Rule::forEach(static function (mixed $value, string $attribute, array $data, mixed $context): array {
                    $max = is_array($context) && ($context['discount_type'] ?? null) === DiscountType::Percentage->value
                        ? 100
                        : 999999999.99;

                    return [
                        'required_with:cart.*.discount_type',
                        'nullable',
                        'numeric',
                        'min:0',
                        "max:{$max}",
                    ];
                }),
                'cart.*.discount_type' => ['required_with:cart.*.discount_amount', 'nullable', Rule::enum(DiscountType::class)],

                'meta.store_id' => [
                    'required',
                    'integer',
                    Rule::in([$storeId]),
                    Rule::exists('stores', 'id')->where('company_id', $companyId)->where('is_active', true),
                ],
                'meta.company_id' => [
                    'required',
                    'integer',
                    Rule::in([$companyId]),
                    'exists:companies,id',
                ],
                'meta.customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('company_id', $companyId)->where('is_active', true)],
                'meta.payment_method' => ['required', Rule::enum(PaymentMethod::class)],
                'meta.global_discount_amount' => [
                    'required_with:meta.global_discount_type',
                    'nullable',
                    'numeric',
                    'min:0',
                    'max:'.(($metaData['global_discount_type'] ?? null) === DiscountType::Percentage->value ? 100 : 999999999.99),
                ],
                'meta.global_discount_type' => ['required_with:meta.global_discount_amount', 'nullable', Rule::enum(DiscountType::class)],
                'meta.shipping_destination_id' => ['nullable', 'integer', Rule::exists('shipping_destinations', 'id')->where('company_id', $companyId)->where('store_id', $storeId)->where('is_active', true)],
                'meta.shipping_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
                'meta.shipping_address' => ['nullable', 'string', 'max:65535'],
                'meta.draft_invoice_id' => ['nullable', 'integer', Rule::exists('sale_invoices', 'id')->where('company_id', $companyId)->where('store_id', $storeId)],
                'meta.hold_reference' => ['nullable', 'string', 'max:255'],
                'meta.extra_items' => ['nullable', 'array'],
                'meta.extra_items.*.name' => ['required', 'string', 'max:255'],
                'meta.extra_items.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
                'meta.extra_items.*.action_type' => ['required', Rule::enum(ExtraItemActionType::class)],
                'meta.extra_items.*.notes' => ['nullable', 'string', 'max:65535'],
            ],
            [
                'cart.required' => __('pos.cart_empty'),
                'cart.min' => __('pos.cart_empty'),
                'meta.store_id.required' => __('pos.select_store_first'),
                'meta.store_id.in' => __('pos.store_not_found'),
                'meta.store_id.exists' => __('pos.store_not_found'),
                'meta.customer_id.exists' => __('pos.customer_inactive'),
                'meta.shipping_destination_id.exists' => __('pos.shipping_destination_inactive'),
                'meta.draft_invoice_id.exists' => __('pos.draft_not_found'),
            ]
        )->validate();

        $variantIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['variant_id'],
            $cartData
        )));

        $variantsById = ProductVariant::query()
            ->filterByStore($storeId)
            ->whereIn('id', $variantIds)
            ->with(['product', 'unitOfMeasure'])
            ->get()
            ->keyBy('id');

        $uomService = UnitOfMeasureService::make();

        foreach ($cartData as $index => $item) {
            /** @var ProductVariant|null $variant */
            $variant = $variantsById->get((int) $item['variant_id']);
            if (! $variant || ! $variant->unitOfMeasure) {
                continue;
            }

            if ($error = $uomService->validateQuantity($variant->unitOfMeasure, (float) $item['qty'], $variant->full_qualified_name)) {
                throw ValidationException::withMessages([
                    "cart.{$index}.qty" => $error,
                ]);
            }
        }
    }
}
