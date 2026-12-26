<?php

namespace App\Filament\Concerns\PosTerminal;

use App\Enums\SoundType;
use App\Filament\Pages\PosTerminal;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;

/** @mixin PosTerminal */
trait Authorization
{
    public static function canAccess(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user || ! $user->can('access_pos')) {
            return false;
        }

        if (! $user->isSuperAdmin() && blank($user->company_id)) {
            return false;
        }

        return true;
    }

    #[Computed]
    public function canCheckout(): bool
    {
        return $this->user->can('access_pos')
            && ($this->user->can('create_sale_invoice') || $this->user->can('update_sale_invoice'))
            && $this->user->can('finalize_sale_invoice');
    }

    #[Computed]
    public function canHoldCart(): bool
    {
        return $this->user->can('access_pos')
            && ($this->user->can('create_sale_invoice') || $this->user->can('update_sale_invoice'));
    }

    #[Computed]
    public function canDiscardDraft(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('delete_sale_invoice');
    }

    #[Computed]
    public function canCreateCustomer(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('create_customer');
    }

    #[Computed]
    public function canCreateShippingDestination(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('create_shipping_destination');
    }

    #[Computed]
    public function canPrintReceipt(): bool
    {
        return $this->user->can('view_sale_invoice');
    }

    #[Computed]
    public function canManageOwnShift(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('manage_own_cash_shift');
    }

    #[Computed]
    public function canViewShiftSummary(): bool
    {
        return $this->user->can('view_cash_shift');
    }

    #[Computed]
    public function canCreateSaleReturn(): bool
    {
        return $this->user->can('access_pos')
            && $this->user->can('create_sale_return');
    }

    /**
     * Authorize a POS action against page access and all required Spatie permissions.
     *
     * @param  array<int, string>  $permissions
     */
    private function authorizeAction(
        array $permissions,
        ?string $title = null,
        bool $dispatchErrorSound = false,
        bool $sendNotification = true,
    ): bool {
        if (static::canAccess() && $this->hasAllPermissions($permissions)) {
            return true;
        }

        if ($sendNotification) {
            Notification::make()
                ->danger()
                ->title($title ?? __('pos.operation_failed'))
                ->body(__('pos.unauthorized_action'))
                ->send();
        }

        if ($dispatchErrorSound) {
            $this->dispatchSound(SoundType::Error);
        }

        return false;
    }

    /**
     * Verify the authenticated user holds every permission in the list.
     *
     * @param  array<int, string>  $permissions
     */
    private function hasAllPermissions(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (! $this->user->can($permission)) {
                return false;
            }
        }

        return true;
    }
}
