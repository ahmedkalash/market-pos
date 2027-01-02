<?php

namespace App\Models;

use App\Contracts\FinalizableDocument;
use App\Enums\PurchaseReturnStatus;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\ProtectsFinalizedDocument;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseReturn extends Model implements FinalizableDocument
{
    use BelongsToCompany, BelongsToStore, ProtectsFinalizedDocument;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'store_id',
        'vendor_id',
        'original_invoice_id',
        'return_number',
        'vendor_credit_ref',
        'return_reason',
        'status',
        'discount_type',
        'discount_amount',
        'global_discount_amount',
        'grand_total_discount',
        'subtotal',
        'total_before_tax',
        'total_tax_amount',
        'extra_items_total',
        'total_amount',
        'notes',
        'returned_at',
        'finalized_at',
        'finalized_by',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PurchaseReturnStatus::class,
            'returned_at' => 'date',
            'finalized_at' => 'datetime',
            'discount_amount' => 'decimal:2',
            'global_discount_amount' => 'decimal:2',
            'grand_total_discount' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'total_before_tax' => 'decimal:2',
            'total_tax_amount' => 'decimal:2',
            'extra_items_total' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    public function subtotalsAfterItemDiscountSum(): float
    {
        return (float) $this->items()->sum('line_total_discount');
    }

    public function isFinalized(): bool
    {
        return $this->status === PurchaseReturnStatus::Finalized;
    }

    public function isDraft(): bool
    {
        return $this->status === PurchaseReturnStatus::Draft;
    }

    /**
     * @return BelongsTo<PurchaseInvoice, $this>
     */
    public function originalInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'original_invoice_id');
    }

    /**
     * @return BelongsTo<Vendor, $this>
     */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * @return HasMany<PurchaseReturnItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    /**
     * @return HasMany<PurchaseReturnExtraItem, $this>
     */
    public function extraItems(): HasMany
    {
        return $this->hasMany(PurchaseReturnExtraItem::class);
    }

    public function calculateExtraItemsTotal(): float
    {
        $this->loadMissing(['extraItems']);

        return (float) $this->extraItems->sum('signed_amount');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withoutGlobalScope('store');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by')->withoutGlobalScope('store');
    }

    #[Scope]
    public function finalized(Builder $query): Builder
    {
        return $query->where('status', PurchaseReturnStatus::Finalized);
    }

    #[Scope]
    public function draft(Builder $query): Builder
    {
        return $query->where('status', PurchaseReturnStatus::Draft);
    }
}
