<?php

namespace App\Support;

use Illuminate\Contracts\Routing\UrlRoutable;

final class MarketLinks
{
    /** Preserve an explicit URL hint between browsing requests, without storing it as a session choice. */
    public static function route(string $name, mixed $parameters = [], bool $absolute = true): string
    {
        $market = request()->attributes->get('market_preview_context');
        if ($market && $market['source'] === 'url' && in_array($market['code'], ['AE', 'QA', 'OM'], true)) {
            $parameters = $parameters instanceof UrlRoutable || ! is_array($parameters) ? [$parameters] : $parameters;
            $parameters['country'] = $market['code'];
        }

        return route($name, $parameters, $absolute);
    }
}
