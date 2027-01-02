<?php

namespace App\Models;

use App\Contracts\CompanyWideSharedEntity;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActiveStatus;
use App\Models\Concerns\HasLocalizedName;
use App\Models\Concerns\ProtectsSharedEntityActiveStatus;
use Illuminate\Database\Eloquent\Model;

class Brand extends Model implements CompanyWideSharedEntity
{
    use BelongsToCompany;
    use HasActiveStatus;
    use HasLocalizedName;
    use ProtectsSharedEntityActiveStatus;

    /**
     * Default attribute values for newly instantiated models (overwritten by DB values on existing records).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    protected $fillable = [
        'company_id',
        'name_ar',
        'name_en',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
