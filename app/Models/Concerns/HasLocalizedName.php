<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Casts\Attribute;

trait HasLocalizedName
{
    /**
     * Get the localized name using the active language suffix with fallback.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (): string => (string) ($this->{lang_suffix('name')} ?? $this->name_ar ?? $this->name_en ?? ''),
        );
    }
}
