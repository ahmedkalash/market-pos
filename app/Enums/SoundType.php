<?php

namespace App\Enums;

use Livewire\Component;

enum SoundType: string
{
    case ScanAdd = 'scan_add';
    case ItemRemoved = 'item_removed';
    case Warning = 'warning';
    case Error = 'error';
    case CheckoutSuccess = 'checkout_success';
    case ActionSuccess = 'action_success';

    /**
     * Get all backed string values for sound cues.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Get the browser/Livewire event name used to dispatch this sound cue.
     */
    public function eventName(): string
    {
        return 'play-sound';
    }

    /**
     * Dispatch this sound cue event on a Livewire component instance.
     */
    public function dispatch(?Component $livewire): void
    {
        $livewire?->dispatch($this->eventName(), type: $this->value);
    }
}
