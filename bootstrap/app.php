<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void { require __DIR__.'/../routes/market-webhook.php'; },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [SetLocale::class]);
        $middleware->encryptCookies(except: ['_fbp', '_fbc']);
        $middleware->validateCsrfTokens(except: ['payments/myfatoorah/webhook', 'payments/tabby/webhook', 'payments/tamara/webhook']);
        $middleware->alias(['admin' => EnsureAdmin::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => route('admin.login'));
        $middleware->redirectUsersTo(fn (Request $request) => route('admin.dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['country_credentials', 'twilio_to', 'twilio_approved_to', 'twilio_recipient_consent', 'twilio_recipient_revision']);
        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, Request $r) {
            if ($r->routeIs('checkout.*') && \App\Services\Storefront\MarketCheckout::enabled()) {
                // A final COD validation/stock change must not flash phone, address or coordinates into old input.
                return response()->json(['code'=>'delivery_validation_failed','errors'=>$e->errors()],422,
                    ['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow']);
            }
            return null;
        });
    })->create();
