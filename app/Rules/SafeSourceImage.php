<?php

namespace App\Rules;

use App\Services\ImageService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class SafeSourceImage implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail('validation.image')->translate();

            return;
        }

        $info = @getimagesize($value->getRealPath());
        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if (! in_array($info['mime'] ?? null, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $fail('validation.mimes')->translate(['values' => 'JPG, PNG, WebP']);
        } elseif ($width < 1 || $height < 1 || $width > 12_000 || $height > 12_000 || $width * $height > ImageService::MAX_PIXELS) {
            $fail('The :attribute dimensions exceed the safe image processing limit.');
        }
    }
}
