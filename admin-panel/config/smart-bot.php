<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API service base URL
    |--------------------------------------------------------------------------
    | Base URL of api-service used by the admin panel to call the
    | /api/internal/* bot endpoints.
    */
    'api_url' => env('BOT_API_BASE_URL', 'http://127.0.0.1:8001'),

    /*
    |--------------------------------------------------------------------------
    | Internal admin token
    |--------------------------------------------------------------------------
    | Shared secret sent as X-Internal-Token to api-service. Used by Test Lab
    | and by admin bot operations (order cancel / liquidation).
    | Must match INTERNAL_ADMIN_TOKEN on api-service. Empty disables the calls.
    */
    'internal_admin_token' => env('INTERNAL_ADMIN_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Default test user
    |--------------------------------------------------------------------------
    | User id pre-selected in the Test Lab UI when no user is specified.
    */
    'test_user_id' => env('BOT_TEST_USER_ID', 2),
];
