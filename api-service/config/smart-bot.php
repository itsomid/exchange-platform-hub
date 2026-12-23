<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reference exchange driver
    |--------------------------------------------------------------------------
    | Which implementation of ExchangeContract the smart trading bot uses.
    |   - "binance" → real omnibus Binance account (production)
    |   - "fake"    → in-memory FakeBotExchange for the admin Test Lab harness
    */
    'exchange_driver' => env('BOT_EXCHANGE_DRIVER', 'binance'),

    /*
    |--------------------------------------------------------------------------
    | Internal admin token
    |--------------------------------------------------------------------------
    | Shared secret used by admin-panel to call the protected
    | /api/internal/bot-test/* and /api/internal/bot-admin/* endpoints.
    | Test Lab stays blocked in production by middleware; admin operations
    | work in production too. Empty disables the endpoints entirely.
    */
    'internal_admin_token' => env('INTERNAL_ADMIN_TOKEN', ''),
];
