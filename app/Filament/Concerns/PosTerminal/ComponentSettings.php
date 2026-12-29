<?php

namespace App\Filament\Concerns\PosTerminal;

use App\Filament\Pages\PosTerminal;
use BackedEnum;
use Illuminate\Contracts\Support\Htmlable;

/** @mixin PosTerminal */
trait ComponentSettings
{
    /**
     * Single source of truth for POS Terminal keyboard shortcuts.
     *
     * @var array<string, string>
     */
    public const array SHORTCUTS = [
        'barcode' => 'F2',
        'search' => 'F3',
        'clear_cart' => 'F4',
        'held_carts' => 'F6',
        'held_carts_alt' => 'Alt+H',
        'hold_cart' => 'F8',
        'sale_return' => 'F9',
    ];

    public function getView(): string
    {
        return 'filament.pages.pos-terminal';
    }

    public function getLayout(): string
    {
        // Use base layout to hide the standard panel sidebar and topbar for true full screen
        return 'filament-panels::components.layout.base';
    }

    public static function getDefaultSlug(): string
    {
        return 'pos';
    }

    public function getTitle(): string | Htmlable
    {
        return __('pos.terminal');
    }

    public function getHeading(): string | Htmlable
    {
        return ''; // Hide default heading to save space
    }

    public function getBreadcrumbs(): array
    {
        return []; // Hide breadcrumbs to save space
    }

    public static function getNavigationIcon(): string | BackedEnum | Htmlable | null
    {
        return 'heroicon-o-computer-desktop';
    }

    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    public static function getNavigationLabel(): string
    {
        return __('pos.terminal');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('pos.register');
    }
}
