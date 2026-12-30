<?php

namespace App\Providers;

use App\Http\Middleware\AppLocale;
use App\Http\Middleware\ApplyTenantScopes;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\User;
use App\Observers\ProductVariantObserver;
use App\Observers\UserObserver;
use BezhanSalleh\LanguageSwitch\Enums\TriggerStyle;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        User::observe(UserObserver::class);
        ProductVariant::observe(ProductVariantObserver::class);

        $this->registerMorphMap();
        $this->implicitlyGrantSuperAdminAllPermissions();

        $this->registerDynamicPermissionsGate();

        $this->configureFilamentComponentsDefaults();
        $this->configureNumberLocale();

        Livewire::addPersistentMiddleware([
            ApplyTenantScopes::class,
            AppLocale::class,
        ]);

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch): void {
            $switch
                ->userPreferredLocale(static fn (): string => is_bilingual_enabled() ? config('app.locale', 'ar') : 'ar')
                ->locales(static fn (): array => is_bilingual_enabled() ? ['en', 'ar'] : ['ar'])
                ->visible(static fn (): bool => is_bilingual_enabled())
                ->nativeLabel()
                ->trigger(TriggerStyle::IconLabel, icon: Heroicon::Language);
        });

        Filament::serving(static function (): void {
            if (! is_bilingual_enabled()) {
                app()->setLocale('ar');
                Carbon::setLocale('ar_EG');
            }
        });
    }

    private function configureNumberLocale(): void
    {
        Number::useLocale('en');
    }

    private function configureFilamentComponentsDefaults(): void
    {
        Select::configureUsing(function (Select $component) {
            $component->native(false);
        });

        SelectFilter::configureUsing(function (SelectFilter $component) {
            $component->native(false);
        });

        DatePicker::configureUsing(function (DatePicker $component) {
            $component->native(false);
        });

        DateTimePicker::configureUsing(function (DateTimePicker $component) {
            $component->native(false);
        });

        Table::configureUsing(function (Table $table): void {
            $table->defaultNumberLocale('en');
            // Default format for ->date() columns
            $table->defaultDateDisplayFormat('d-m-Y');
            // Default format for ->dateTime() columns
            $table->defaultDateTimeDisplayFormat('d-m-Y h:i A');
        });
    }

    private function implicitlyGrantSuperAdminAllPermissions(): void
    {
        // Implicitly grant "Super Admin" role all permissions
        Gate::before(function (User $user, $ability) {
            if ($user->isSuperAdmin()) {
                return true;
            }

            return null;
        });
    }

    /**
     * Register morph aliases for all polymorphic relationships.
     *
     * Storing aliases instead of full class names ensures historical
     * data remains valid if namespaces are ever refactored.
     */
    private function registerMorphMap(): void
    {
        Relation::morphMap([
            'purchase_invoice' => PurchaseInvoice::class,
            'purchase_return' => PurchaseReturn::class,
        ]);
    }

    private function registerDynamicPermissionsGate(): void
    {
        // Dynamic Gate to bypass the need for individual Policy classes
        Gate::before(function (User $user, $ability, $models) {

            // Standard Laravel or specific gates to skip
            $standardLaravelAbilities = ['access-admin-panel', 'use-translation-manager'];

            if (in_array($ability, $standardLaravelAbilities)) {
                return null;
            }

            // Get the model class or instance
            $model = $models[0] ?? null;
            $modelName = is_string($model) ? class_basename($model) : ($model ? class_basename(get_class($model)) : null);

            // The default expected Spatie permission is the raw ability
            $permissionName = $ability;

            if ($modelName) {
                // Map 'viewAny' on 'Store' to 'view_any_store'
                $snakeAbility = Str::snake($ability);
                $snakeModel = Str::snake($modelName);
                $permissionName = "{$snakeAbility}_{$snakeModel}";
            }

            $registrar = app(PermissionRegistrar::class);
            $permissions = $registrar->getPermissions();
            $guardName = 'web';

            // Check if the primary targeted permission exists in the database
            $primaryExists = $permissions->where('name', $permissionName)->where('guard_name', $guardName)->isNotEmpty();
            // Check if the raw fallback ability exists in the database
            $fallbackExists = $permissions->where('name', $ability)->where('guard_name', $guardName)->isNotEmpty();

            if (! $primaryExists && ! $fallbackExists) {
                return null;
            }

            $hasPermission = ($primaryExists && $user->hasPermissionTo($permissionName, $guardName)) ||
                             ($fallbackExists && $user->hasPermissionTo($ability, $guardName));

            if ($hasPermission) {
                return true;
            }

            // If permission exists but user doesn't have it
            return false;
        });
    }
}
