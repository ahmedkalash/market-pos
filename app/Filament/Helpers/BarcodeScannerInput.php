<?php

namespace App\Filament\Helpers;

use App\Enums\BarcodeScanStatus;
use App\Enums\SoundType;
use App\Models\ProductVariant;
use App\Services\BarcodeLookupService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use LogicException;

/**
 * Reusable Filament barcode scanner field for Back-Office invoice and return forms.
 *
 * Pre-configures a non-dehydrated (`dehydrated(false)`), auto-focused `TextInput`
 * named `barcode_scanner` by default. Scanning or pressing Enter blurs the input
 * (`live(onBlur: true)`), normalizes the scanned value and queries the store-scoped
 * barcode B-Tree index via {@see BarcodeLookupService}, clears the input, and either
 * invokes the configured {@see onFound()} handler or dispatches a warning notification,
 * error sound, and `focus-barcode` refocus event.
 *
 * Expects a store field on the form (default `store_id`) to enforce multi-store isolation.
 * Uses global `app.*` translations by default while allowing per-form overrides via
 * standard Filament fluent methods (`label()`, `placeholder()`, `helperText()`) and
 * scanner-specific fluent methods (`notFoundMessage()`, `inactiveMessage()`, etc.).
 */
class BarcodeScannerInput extends TextInput
{
    /** @var (Closure(ProductVariant, Get, Set, mixed): void)|null */
    protected ?Closure $onFoundCallback = null;

    protected bool | Closure $requireStock = true;

    protected bool | Closure $requireActive = true;

    protected string | Closure $storeField = 'store_id';

    protected string | Closure | null $missingStoreMessage = null;

    protected string | Closure | null $notFoundMessage = null;

    protected string | Closure | null $inactiveMessage = null;

    protected string | Closure | null $outOfStockMessage = null;

    public static function getDefaultName(): ?string
    {
        return 'barcode_scanner';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->dehydrated(false)
            ->columnSpan(1)
            ->label(static fn (): string => __('app.barcode_scanner'))
            ->placeholder(static fn (): string => __('app.scan_barcode'))
            ->helperText(static fn (): string => __('app.barcode_scanner_helper'))
            ->hiddenOn('view')
            ->autofocus()
            ->extraInputAttributes([
                'x-on:focus-barcode.window' => 'setTimeout(() => $el.focus(), 10)',
                // Prevent USB scanner trailing Enter from submitting the whole form; blur triggers lookup.
                'x-on:keydown.enter.prevent' => '$el.blur()',
            ])
            ->live(onBlur: true)
            ->prefixAction(
                Action::make('search')
                    ->icon('heroicon-m-magnifying-glass')
                    ->label(static fn (): string => __('app.search'))
            )
            ->afterStateUpdated(static function ($state, Set $set, Get $get, mixed $livewire, self $component): void {
                $component->handleScannedBarcode($state, $set, $get, $livewire);
            });
    }

    /**
     * Register the callback invoked when a barcode resolves cleanly for the current form rules.
     *
     * @param  Closure(ProductVariant, Get, Set, mixed): void  $callback
     */
    public function onFound(Closure $callback): static
    {
        $this->onFoundCallback = $callback;

        return $this;
    }

    /**
     * Require stock quantity > 0 on scan (true for sales; false for restocking purchases & returns).
     */
    public function requireStock(bool | Closure $condition = true): static
    {
        $this->requireStock = $condition;

        return $this;
    }

    /**
     * Require product and variant to both be active (true for sales & purchases; false for returns).
     */
    public function requireActive(bool | Closure $condition = true): static
    {
        $this->requireActive = $condition;

        return $this;
    }

    /**
     * Set the form field name used to read the active store ID (defaults to `store_id`).
     */
    public function storeField(string | Closure $field): static
    {
        $this->storeField = $field;

        return $this;
    }

    /**
     * Override the warning shown when scanning before a store is selected.
     */
    public function missingStoreMessage(string | Closure | null $message): static
    {
        $this->missingStoreMessage = $message;

        return $this;
    }

    /**
     * Override the warning shown when no matching barcode exists in the selected store.
     */
    public function notFoundMessage(string | Closure | null $message): static
    {
        $this->notFoundMessage = $message;

        return $this;
    }

    /**
     * Override the warning shown when an inactive product/variant is scanned with `requireActive(true)`.
     */
    public function inactiveMessage(string | Closure | null $message): static
    {
        $this->inactiveMessage = $message;

        return $this;
    }

    /**
     * Override the warning shown when a zero-stock variant is scanned with `requireStock(true)`.
     */
    public function outOfStockMessage(string | Closure | null $message): static
    {
        $this->outOfStockMessage = $message;

        return $this;
    }

    /**
     * Execute barcode normalization, store-scoped lookup, and UI feedback after input blur/Enter.
     */
    protected function handleScannedBarcode(mixed $state, Set $set, Get $get, mixed $livewire): void
    {
        if (blank($state)) {
            return;
        }

        if (! $this->onFoundCallback instanceof Closure) {
            throw new LogicException('BarcodeScannerInput requires an ->onFound(...) callback.');
        }

        $set($this->getName(), null);

        $storeField = (string) $this->evaluate($this->storeField);
        $storeId = $get($storeField);

        if (blank($storeId)) {
            $missingStoreTitle = $this->evaluate($this->missingStoreMessage) ?? __('app.select_store_first');
            $this->dispatchWarning((string) $missingStoreTitle, $livewire);

            return;
        }

        $result = BarcodeLookupService::make()->lookup(
            rawBarcode: (string) $state,
            storeId: (int) $storeId,
            requireStock: (bool) $this->evaluate($this->requireStock),
            requireActive: (bool) $this->evaluate($this->requireActive),
        );

        if ($result->isFound() && $result->variant !== null) {
            ($this->onFoundCallback)($result->variant, $get, $set, $livewire);

            return;
        }

        $productName = $result->productName() ?? __('app.unknown_product');

        $warningTitle = match ($result->status) {
            BarcodeScanStatus::Inactive => $this->evaluate($this->inactiveMessage, ['name' => $productName])
                ?? __('app.product_inactive', ['name' => $productName]),
            BarcodeScanStatus::OutOfStock => $this->evaluate($this->outOfStockMessage, ['name' => $productName])
                ?? __('app.product_out_of_stock', ['name' => $productName]),
            default => $this->evaluate($this->notFoundMessage)
                ?? __('app.product_not_found'),
        };

        $this->dispatchWarning((string) $warningTitle, $livewire);
    }

    /**
     * Dispatch a standardized warning notification, error sound, and scanner refocus event.
     */
    protected function dispatchWarning(string $title, mixed $livewire): void
    {
        Notification::make()
            ->warning()
            ->title($title)
            ->send();

        SoundType::Error->dispatch($livewire);
        $livewire->dispatch('focus-barcode');
    }
}
