<?php

return [
    // Sandbox only. Legacy production integration remains completely separate.
    'enabled' => env('MARKET_MF_SANDBOX_ENABLED', false),
    'origin' => env('MARKET_MF_SANDBOX_RETURN_ORIGIN'),
    'private_ingress_confirmed' => env('MARKET_MF_SANDBOX_PRIVATE_INGRESS_CONFIRMED', false),
    'accounts' => collect(['AE', 'QA', 'OM'])->mapWithKeys(fn ($cc) => [$cc => [
        'api_key' => env('MARKET_MF_SANDBOX_'.$cc.'_TOKEN'),
        'webhook_secret' => env('MARKET_MF_SANDBOX_'.$cc.'_WEBHOOK_SECRET'),
    ]])->all(),
];
