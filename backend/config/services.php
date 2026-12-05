<?php

declare(strict_types=1);

return [
    'ecpay' => [
        'enabled' => env('ECPAY_STAGE_ENABLED', false),
        'merchant_id' => env('ECPAY_MERCHANT_ID'),
        'hash_key' => env('ECPAY_HASH_KEY'),
        'hash_iv' => env('ECPAY_HASH_IV'),
        'return_url' => env('ECPAY_RETURN_URL'),
    ],
    'mock_payment' => [
        'url' => env('MOCK_PAYMENT_URL', 'http://mock-payment:8000'),
    ],
    'payment_notifications' => [
        'key' => env('STORE_ORDERING_PAYMENT_HMAC_KEY'),
        'url' => 'http://app:8000/api/payment-notifications',
    ],
];
