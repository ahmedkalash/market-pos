<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\Customers\Pages\ManageCustomers;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\Customers\Tables\CustomersTable;
use App\Models\Customer;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string | BackedEnum | null $navigationIcon = Heroicon::Users;

    public static function getNavigationGroup(): ?string
    {
        return __('customer.navigation_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('customer.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('customer.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('customer.plural_model_label');
    }

    public static function canViewAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_any_customer') ?? false;
    }

    public static function canView(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('view_customer') ?? false;
    }

    public static function canCreate(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('create_customer') ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->can('update_customer') ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return ($user?->isCompanyLevel() ?? false) && $user->can('delete_customer');
    }

    public static function canDeleteAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return ($user?->isCompanyLevel() ?? false) && $user->can('delete_any_customer');
    }

    public static function form(Schema $schema): Schema
    {
        return CustomerForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustomersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCustomers::route('/'),
        ];
    }
}
