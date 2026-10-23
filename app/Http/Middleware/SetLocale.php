<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supportedLocales = ['ar', 'fr', 'en'];
        $fallbackLocale = config('app.locale', 'ar');
        $locale = session('locale', $fallbackLocale);

        if (! in_array($locale, $supportedLocales, true)) {
            $locale = $fallbackLocale;
        }

        app()->setLocale($locale);

        return $next($request);
    }
}
