<?php

namespace App\Models;

use App\Contracts\CompanyWideSharedEntity;
use App\Models\Concerns\HasActiveStatus;
use App\Models\Concerns\ProtectsSharedEntityActiveStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model implements CompanyWideSharedEntity
{
    use Concerns\BelongsToCompany;
    use HasActiveStatus;
    use HasFactory;
    use ProtectsSharedEntityActiveStatus;

    /**
     * Default attribute values for newly instantiated models (overwritten by DB values on existing records).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'company_id',
        'name',
        'email',
        'phone',
        'address',
        'tax_number',
        'is_active',
    ];

    /**
     * @return HasMany<SaleInvoice>
     */
    public function saleInvoices(): HasMany
    {
        return $this->hasMany(SaleInvoice::class);
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
