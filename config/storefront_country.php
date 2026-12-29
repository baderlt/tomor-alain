<?php

return [
    'admin_preview_orders' => env('STORE_ADMIN_PREVIEW_ORDERS', true),
    'notification_preview' => env('STORE_MARKET_NOTIFICATION_PREVIEW', false),
    'payment_preview' => env('STORE_MARKET_PAYMENT_PREVIEW', false),
    'order_preview' => env('STORE_MARKET_ORDER_PREVIEW', false),
    'checkout_preview' => env('STORE_MARKET_CHECKOUT_PREVIEW', false),
    'cart_preview' => env('STORE_MARKET_CART_PREVIEW', false),
    'catalog_preview' => env('STORE_MARKET_CATALOG_PREVIEW', false),
    // Empty by default. Only direct peers authenticated at the origin may be trusted.
    // Off unless the deployment explicitly selects a verified address source
    // and supplies a private local file. Never load a database from a URL.
    'geoip_source' => env('STORE_GEOIP_SOURCE', 'off'),
    'geoip_database' => env('STORE_GEOIP_DATABASE'),
    'cloudflare_edges' => array_values(array_filter(array_map('trim',
        explode(',', (string) env('STORE_CLOUDFLARE_EDGE_CIDRS', ''))
    ))),
];
