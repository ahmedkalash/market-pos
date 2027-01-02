<?php

namespace App\Filament\Concerns\PosTerminal;

use App\Filament\Pages\PosTerminal;
use App\Filament\Resources\SaleReturnInvoices\SaleReturnInvoiceResource;
use App\Models\SaleInvoice;
use App\Support\RpcResponse;

/** @mixin PosTerminal */
trait HandlesPosSaleReturns
{
    /**
     * Look up a sale invoice by exact invoice number for starting a sale return from POS.
     *
     * @return array<string, mixed>
     */
    public function lookupReturnableInvoice(string $invoiceNumber): array
    {
        $trimmed = trim($invoiceNumber);

        return $this->runPosRpc(
            logLabel: 'POS Lookup Returnable Invoice',
            permissions: ['create_sale_return'],
            callback: function () use ($trimmed): array {
                $validator = validator(
                    ['invoice_number' => $trimmed],
                    ['invoice_number' => ['required', 'string', 'max:100']]
                );

                if ($validator->fails()) {
                    return RpcResponse::fromValidator($validator);
                }

                $invoice = SaleInvoice::query()
                    ->with(['customer:id,name', 'store:id,name_en,name_ar,is_active'])
                    ->filterByStore((int) $this->storeId)
                    ->where('invoice_number', $trimmed)
                    ->first();

                if (! $invoice && $this->user->isCompanyLevel()) {
                    $invoice = SaleInvoice::query()
                        ->with(['customer:id,name', 'store:id,name_en,name_ar,is_active'])
                        ->where('invoice_number', $trimmed)
                        ->first();
                }

                if (! $invoice) {
                    return RpcResponse::error(
                        message: __('pos.return_invoice_not_found', ['number' => $trimmed])
                    );
                }

                if (! ($invoice->store?->is_active ?? false)) {
                    return RpcResponse::error(
                        message: __('deletion.inactive_store_operation_not_allowed')
                    );
                }

                if ($invoice->isDraft()) {
                    return RpcResponse::error(
                        message: __('pos.return_invoice_is_draft', ['number' => $invoice->invoice_number])
                    );
                }

                if ($invoice->isFullyReturned()) {
                    return RpcResponse::error(
                        message: __('pos.return_invoice_fully_returned', ['number' => $invoice->invoice_number])
                    );
                }

                return RpcResponse::success(data: [
                    'invoice' => $this->formatReturnableInvoicePayload($invoice),
                ]);
            },
            context: ['invoice_number' => $trimmed],
        );
    }

    /**
     * Retrieve the most recent finalized returnable sale invoices for the active store.
     *
     * @return array<string, mixed>
     */
    public function getRecentReturnableInvoices(): array
    {
        return $this->runPosRpc(
            logLabel: 'POS Load Recent Returnable Invoices',
            permissions: ['create_sale_return'],
            callback: function (): array {
                $invoices = SaleInvoice::query()
                    ->filterByStore((int) $this->storeId)
                    ->returnable()
                    ->with(['customer:id,name', 'store:id,name_en,name_ar,is_active'])
                    ->latest('finalized_at')
                    ->limit(6)
                    ->get()
                    ->map(fn (SaleInvoice $invoice): array => $this->formatReturnableInvoicePayload($invoice))
                    ->values()
                    ->all();

                return RpcResponse::success(data: [
                    'invoices' => $invoices,
                ]);
            },
        );
    }

    /**
     * Build the lightweight client preview payload for a returnable sale invoice.
     *
     * @return array<string, mixed>
     */
    private function formatReturnableInvoicePayload(SaleInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer_name' => $invoice->customer?->name ?? __('pos.walk_in'),
            'store_id' => $invoice->store_id,
            'store_name' => $invoice->store?->name ?? '',
            'is_different_store' => (int) $invoice->store_id !== (int) $this->storeId,
            'total_amount' => (float) $invoice->total_amount,
            'payment_method_label' => $invoice->payment_method?->getLabel() ?? '—',
            'return_status' => $invoice->return_status?->value,
            'return_status_label' => $invoice->return_status?->getLabel() ?? '',
            'is_partially_returned' => $invoice->isPartiallyReturned(),
            'finalized_at_formatted' => $invoice->finalized_at?->format('d-m-Y h:i A') ?? '',
            'return_url' => SaleReturnInvoiceResource::getUrl('create', ['original_invoice_id' => $invoice->id]),
        ];
    }
}
