<?php

declare(strict_types=1);

return [
    // Stage 由啟動命令明確提供設定，程式不內建供應商憑證。
    'ecpay' => [
        'enabled' => env('ECPAY_STAGE_ENABLED', false),
        'merchant_id' => env('ECPAY_MERCHANT_ID'),
        'hash_key' => env('ECPAY_HASH_KEY'),
        'hash_iv' => env('ECPAY_HASH_IV'),
        'return_url' => env('ECPAY_RETURN_URL'),
    ],
    // 訂單服務只透過內部 HTTP 存取獨立模擬金流。
    'mock_payment' => [
        'url' => env('MOCK_PAYMENT_URL', 'http://mock-payment:8000'),
    ],
    // 通知派送以共享簽章金鑰驗證原始本文，目的地固定為訂單機器入口。
    'payment_notifications' => [
        'key' => env('STORE_ORDERING_PAYMENT_HMAC_KEY'),
        'url' => 'http://app:8000/api/payment-notifications',
    ],
];
