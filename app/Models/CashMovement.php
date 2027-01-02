<?php

namespace App\Models;

use App\Contracts\ImmutableLedgerRecord;
use App\Enums\CashMovementType;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\PreventsLedgerDeletion;
use Database\Factories\CashMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashMovement extends Model implements ImmutableLedgerRecord
{
    /** @use HasFactory<CashMovementFactory> */
    use BelongsToCompany, BelongsToStore, HasFactory, PreventsLedgerDeletion;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'store_id',
        'cash_shift_id',
        'user_id',
        'type',
        'amount',
        'reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CashMovementType::class,
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<CashShift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class, 'cash_shift_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withoutGlobalScope('store');
    }

    public function signedAmount(): float
    {
        return round((float) $this->amount * $this->type->direction(), 2);
    }
}
