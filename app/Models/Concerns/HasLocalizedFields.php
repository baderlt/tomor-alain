<?php

namespace App\Models\Concerns;

trait HasLocalizedFields
{
    public function localized(string $field, ?string $locale = null): ?string
    {
        $locale = in_array($locale ?? app()->getLocale(), ['ar', 'fr', 'en'], true)
            ? ($locale ?? app()->getLocale())
            : config('app.fallback_locale', 'ar');

        foreach (array_unique([$locale, config('app.fallback_locale', 'ar'), 'ar', 'en', 'fr']) as $candidate) {
            if ($value = $this->getAttribute("{$field}_{$candidate}")) {
                return $value;
            }
        }

        return null;
    }

    public function getDisplayNameAttribute(): ?string
    {
        return $this->localized('name') ?? $this->localized('title');
    }
}
