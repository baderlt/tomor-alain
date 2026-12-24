<?php

return [
    // Explicit private staging acceptance only; local and production never send.
    'enabled' => env('MARKET_TWILIO_STAGING_SEND', false),
    'template' => env('MARKET_TWILIO_APPROVED_CONTENT_SID'),
    'failure_template' => env('MARKET_TWILIO_APPROVED_FAILURE_CONTENT_SID'),
    'schema' => env('MARKET_TWILIO_APPROVED_SCHEMA'),
    'recipients' => [
        'AE' => env('MARKET_TWILIO_CONSENT_AE'), 'QA' => env('MARKET_TWILIO_CONSENT_QA'),
        'OM' => env('MARKET_TWILIO_CONSENT_OM'),
    ],
];
