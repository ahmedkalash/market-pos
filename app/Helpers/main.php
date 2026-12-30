<?php

if (! function_exists('is_standard_role')) {
    function is_standard_role(string $role): bool
    {
        return array_key_exists($role, config('company_standard_roles', [])['roles']);
    }
}

if (! function_exists('is_bilingual_enabled')) {
    function is_bilingual_enabled(): bool
    {
        return (bool) config('app.bilingual_enabled', false);
    }
}

if (! function_exists('lang_suffix')) {
    function lang_suffix(?string $path = null): string
    {
        return ($path ?? '').'_'.(is_bilingual_enabled() ? app()->getLocale() : 'ar');
    }
}
