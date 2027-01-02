<?php

namespace App\Models;

use App\Contracts\ImmutableLedgerRecord;
use App\Enums\CashShiftStatus;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\PreventsLedgerDeletion;
use App\Services\CashShiftService;
use Database\Factories\CashShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashShift extends Model implements ImmutableLedgerRecord
{
    /** @use HasFactory<CashShiftFactory> */
    use BelongsToCompany, BelongsToStore, HasFactory, PreventsLedgerDeletion;

    /** @var array<string, mixed>|null */
    protected ?array $cachedBreakdown = null;

    protected ?string $cachedBreakdownKey = null;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'store_id',
        'user_id',
        'closed_by',
        'status',
        'open_lock',
        'opening_float',
        'expected_cash',
        'actual_cash',
        'variance',
        'opened_at',
        'closed_at',
        'notes',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'open',
        'opening_float' => 0,
    ];

    protected static function booted(): void
    {
        static::saving(function (CashShift $shift): void {
            $status = $shift->status instanceof CashShiftStatus
                ? $shift->status
                : CashShiftStatus::tryFrom((string) $shift->status);

            // Intentional: MySQL treats NULLs as distinct in UNIQUE indexes, so `1` locks one open shift per
            // (company, store, user) atomically while `null` lets closed shifts accumulate without collision.
            $shift->open_lock = $status === CashShiftStatus::Open ? 1 : null;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CashShiftStatus::class,
            'open_lock' => 'integer',
            'opening_float' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'actual_cash' => 'decimal:2',
            'variance' => 'decimal:2',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withoutGlobalScope('store');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withoutGlobalScope('store');
    }

    /**
     * @return HasMany<CashMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    /**
     * @return HasMany<SaleInvoice, $this>
     */
    public function saleInvoices(): HasMany
    {
        return $this->hasMany(SaleInvoice::class);
    }

    /**
     * @return HasMany<SaleInvoice, $this>
     */
    public function finalizedSaleInvoices(): HasMany
    {
        return $this->hasMany(SaleInvoice::class)
            ->finalized();
    }

    /**
     * @return HasMany<SaleReturnInvoice, $this>
     */
    public function saleReturns(): HasMany
    {
        return $this->hasMany(SaleReturnInvoice::class);
    }

    /**
     * @return HasMany<SaleReturnInvoice, $this>
     */
    public function finalizedSaleReturns(): HasMany
    {
        return $this->hasMany(SaleReturnInvoice::class)
            ->finalized();
    }

    public function isOpen(): bool
    {
        return $this->status === CashShiftStatus::Open;
    }

    public function isClosed(): bool
    {
        return $this->status === CashShiftStatus::Closed;
    }

    /**
     * Format a concise display label combining shift ID and cashier name (e.g., "#42 · Ahmed").
     */
    public function displayLabel(): string
    {
        $ownerName = $this->user?->name;

        return filled($ownerName)
            ? "#{$this->id} · {$ownerName}"
            : "#{$this->id}";
    }

    /**
     * Resolve and memoize per-instance shift breakdown cleanly across Filament infolist entries.
     *
     * @return array<string, float|int|null>
     */
    public function resolvedBreakdown(): array
    {
        $statusVal = $this->status instanceof CashShiftStatus ? $this->status->value : (string) $this->status;
        $key = $this->id.':'.$statusVal.':'.($this->updated_at?->timestamp ?? 0);

        if ($this->cachedBreakdown !== null && $this->cachedBreakdownKey === $key) {
            return $this->cachedBreakdown;
        }

        $this->cachedBreakdownKey = $key;

        return $this->cachedBreakdown = CashShiftService::make()->getShiftBreakdown($this);
    }

    /**
     * Clear the per-instance breakdown cache so subsequent reads fetch fresh aggregates.
     */
    public function clearBreakdownCache(): void
    {
        $this->cachedBreakdown = null;
        $this->cachedBreakdownKey = null;
    }

    #[Scope]
    public function open(Builder $query): Builder
    {
        return $query->where('status', CashShiftStatus::Open);
    }

    #[Scope]
    public function closed(Builder $query): Builder
    {
        return $query->where('status', CashShiftStatus::Closed);
    }

    #[Scope]
    public function forUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    #[Scope]
    public function shortVariance(Builder $query): Builder
    {
        return $query->whereNotNull('variance')->where('variance', '<', 0);
    }

    #[Scope]
    public function overVariance(Builder $query): Builder
    {
        return $query->whereNotNull('variance')->where('variance', '>', 0);
    }

    #[Scope]
    public function balanced(Builder $query): Builder
    {
        return $query->whereNotNull('variance')->where('variance', '=', 0);
    }

    #[Scope]
    public function withDiscrepancy(Builder $query): Builder
    {
        return $query->whereNotNull('variance')->where('variance', '!=', 0);
    }

    #[Scope]
    public function varianceState(Builder $query, ?string $state): Builder
    {
        return match ($state) {
            'short' => $query->shortVariance(),
            'over' => $query->overVariance(),
            'balanced' => $query->balanced(),
            'non_zero' => $query->withDiscrepancy(),
            default => $query,
        };
    }
}
