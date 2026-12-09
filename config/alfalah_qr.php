<?php

return [
    // Opt in only after migrations, account setup and a bank-confirmed sandbox test.
    'enabled' => env('ALFALAH_QR_ENABLED', false),
    'environment' => env('ALFALAH_QR_ENVIRONMENT', 'sandbox'),
    'company_id' => (int) env('ALFALAH_QR_COMPANY_ID', 1),
    'user_id' => env('ALFALAH_QR_USER_ID', ''),
    'password' => env('ALFALAH_QR_PASSWORD', ''),
    'hash_key' => env('ALFALAH_QR_HASH_KEY', ''),
    'bank_company_id' => env('ALFALAH_QR_BANK_COMPANY_ID', ''),
    'product_id' => env('ALFALAH_QR_PRODUCT_ID', ''),
    'merchant_id' => env('ALFALAH_QR_MERCHANT_ID', ''),
    'terminal_id' => env('ALFALAH_QR_TERMINAL_ID', ''),
    'merchant_pan' => env('ALFALAH_QR_MERCHANT_PAN', ''),
    'scheme' => env('ALFALAH_QR_SCHEME', 'Raast'),
    'hold_minutes' => (int) env('ALFALAH_QR_HOLD_MINUTES', 15),
];
