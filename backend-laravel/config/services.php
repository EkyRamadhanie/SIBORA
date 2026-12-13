<?php

return [
    'payment' => [
        'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),
    ],

    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'signature_secret' => env('MIDTRANS_SIGNATURE_SECRET'),
        'is_production' => env('MIDTRANS_IS_PRODUCTION', false),
    ],
];