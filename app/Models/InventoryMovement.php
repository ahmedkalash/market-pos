<?php

namespace App\Models;

use App\Contracts\ImmutableLedgerRecord;
use App\Enums\AdjustmentReason;
use App\Enums\MovementDirection;
use App\Enums\MovementType;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\PreventsLedgerDeletion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Immutable inventory movement record.
 *
 * Each row represents a single stock change event. Records are append-only
 * and must never be updated or deleted through application code.
 */
class InventoryMovement extends Model implements ImmutableLedgerRecord
{
    use BelongsToCompany;
    use BelongsToStore;
    use PreventsLedgerDeletion;

    /** @var bool Disable updated_at — movements are immutable. */
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'variant_id',
        'store_id',
        'user_id',
        'type',
        'quantity',
        'direction',
        'reason',
        'notes',
        'reference_type',
        'reference_id',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MovementType::class,
            'direction' => MovementDirection::class,
            'reason' => AdjustmentReason::class,
            'quantity' => 'decimal:4',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScope('store');
    }

    /**
     * Polymorphic reference to the source document (Invoice, PurchaseOrder, etc.).
     *
     * @return MorphTo<Model, $this>
     */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
