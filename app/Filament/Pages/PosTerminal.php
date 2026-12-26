<?php

namespace App\Filament\Pages;

use App\DTOs\Pos\PosProductVariantDTO;
use App\Filament\Concerns\PosTerminal\Authorization;
use App\Filament\Concerns\PosTerminal\ComponentSettings;
use App\Filament\Concerns\PosTerminal\HandlesPosCashShifts;
use App\Filament\Concerns\PosTerminal\HandlesPosCheckoutAndDrafts;
use App\Filament\Concerns\PosTerminal\HandlesPosSaleReturns;
use App\Filament\Concerns\PosTerminal\InteractsWithPosExecution;
use App\Filament\Concerns\PosTerminal\ManagesPosStoreAndCatalog;
use App\Filament\Concerns\PosTerminal\Validation;
use App\Models\ProductVariant;
use App\Models\User;
use Filament\Pages\Page;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;

/**
 * @property-read User $user
 */
class PosTerminal extends Page
{
    use Authorization;
    use ComponentSettings;
    use HandlesPosCashShifts;
    use HandlesPosCheckoutAndDrafts;
    use HandlesPosSaleReturns;
    use InteractsWithPosExecution;
    use ManagesPosStoreAndCatalog;
    use Validation;
    use WithPagination;

    #[Computed]
    public function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->refreshStoreContext($this->resolvePersistedStoreId());
    }

    protected function getViewData(): array
    {
        $paginatedVariants = $this->paginatedVariants();

        // Transform the collection items while keeping the paginator intact
        $paginatedVariants->getCollection()->transform(
            static fn (ProductVariant $variant): array => PosProductVariantDTO::fromModel($variant)->toArray()
        );

        return [
            'products' => $paginatedVariants,
        ];
    }
}
