<?php

return [
    'pixel_id' => env('META_PIXEL_ID', ''),
    'capi_enabled' => (bool) env('META_CAPI_ENABLED', false),
    'access_token' => env('META_CAPI_ACCESS_TOKEN', ''),
    'test_event_code' => env('META_CAPI_TEST_EVENT_CODE', ''),
    'api_version' => env('META_API_VERSION', 'v26.0'),
];
