<?php

namespace App\Http\Controllers;

use App\Enums\InvoiceType;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SaleInvoice;
use App\Models\SaleReturnInvoice;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class PrintInvoiceController extends Controller
{
    public function __invoke(string $type, int | string $id, Request $request)
    {
        $invoiceType = InvoiceType::tryFrom($type) ?? abort(404, 'Invalid invoice type');

        $this->checkPermission($invoiceType);

        $size = $request->query('size', 'thermal');

        $modelClass = match ($invoiceType) {
            InvoiceType::SaleInvoice => SaleInvoice::class,
            InvoiceType::SaleReturn => SaleReturnInvoice::class,
            InvoiceType::PurchaseInvoice => PurchaseInvoice::class,
            InvoiceType::PurchaseReturn => PurchaseReturn::class,
        };

        $invoice = $modelClass::with([
            'store.company',
            'items.variant.product',
            'createdBy',
            'extraItems',
        ])->findOrFail($id);

        if (in_array($invoiceType, [InvoiceType::SaleInvoice, InvoiceType::SaleReturn], true)) {
            $invoice->loadMissing(['customer']);
        } else {
            $invoice->loadMissing(['vendor']);
        }

        if (in_array($invoiceType, [InvoiceType::SaleReturn, InvoiceType::PurchaseReturn], true)) {
            $invoice->loadMissing(['originalInvoice']);
        }

        $viewName = in_array($invoiceType, [InvoiceType::SaleReturn, InvoiceType::PurchaseReturn], true)
            ? 'print.thermal.return'
            : 'print.thermal.invoice';

        return view($viewName, [
            'invoice' => $invoice,
            'type' => $invoiceType->value,
            'store' => $invoice->store,
            'logoUrl' => $this->resolveLogoUrl($invoice->store),
            'receiptAddress' => $this->resolveReceiptAddress($invoice->store),
            'isThermal' => $size === 'thermal',
        ]);
    }

    private function resolveLogoUrl(?Store $store): ?string
    {
        if (! $store || ! $store->shouldShowLogo()) {
            return null;
        }

        $logoPath = trim((string) ($store->company?->logo ?? ''));

        if ($logoPath === '' || ! Storage::disk('public')->exists($logoPath)) {
            return null;
        }

        return Storage::disk('public')->url($logoPath);
    }

    private function resolveReceiptAddress(?Store $store): ?string
    {
        if (! $store || ! $store->shouldShowAddress()) {
            return null;
        }

        $address = trim((string) ($store->address ?? ''));

        return $address !== '' ? $address : null;
    }

    private function checkPermission(InvoiceType $invoiceType): void
    {
        $permission = match ($invoiceType) {
            InvoiceType::SaleInvoice => 'view_sale_invoice',
            InvoiceType::SaleReturn => 'view_sale_return',
            InvoiceType::PurchaseInvoice => 'view_purchase_invoice',
            InvoiceType::PurchaseReturn => 'view_purchase_return',
        };

        Gate::authorize($permission);
    }
}
