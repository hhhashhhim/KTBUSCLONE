<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'bookkaru' => [
        'api_key' => env('BOOKKARU_API_KEY'),
        'user_email' => env('BOOKKARU_USER_EMAIL', 'bookkaru@kt.com'),
        'deduction_percentage' => env('BOOKKARU_DEDUCTION_PERCENTAGE', env('BOOKKARU_REFUND_PERCENTAGE', 0)),
        'refund_percentage' => env('BOOKKARU_REFUND_PERCENTAGE', 0),
    ],

    'online_terminals' => [
        'api_key' => env('ONLINE_TERMINAL_API_KEY', env('BOOKKARU_API_KEY')),
        'user_email' => env('ONLINE_TERMINAL_USER_EMAIL', env('BOOKKARU_USER_EMAIL', 'bookkaru@kt.com')),
        'deduction_percentage' => env('ONLINE_TERMINAL_DEDUCTION_PERCENTAGE', env('BOOKKARU_DEDUCTION_PERCENTAGE', env('BOOKKARU_REFUND_PERCENTAGE', 0))),
        'allowed_sources' => array_filter(array_map('trim', explode(',', env('ONLINE_TERMINAL_ALLOWED_SOURCES', 'Bookkaru,SastaTicket,Sasta Ticket,Bookme')))),
    ],

    'terminal_cancellations' => [
        // Keep disabled until terminal users have completed workflow training.
        'approval_enabled' => env('TERMINAL_CANCELLATION_APPROVAL_ENABLED', false),
    ],

    'terminal_reschedules' => [
        'approval_enabled' => env('TERMINAL_RESCHEDULE_APPROVAL_ENABLED', false),
    ],

    'travel_eye' => [
        'base_url' => env('TRAVEL_EYE_BASE_URL', 'https://hoteleye.punjab.gov.pk'),
        'verify_path' => env('TRAVEL_EYE_VERIFY_PATH', '/TravelEyeApiPost/verify'),
        'timeout' => (int) env('TRAVEL_EYE_TIMEOUT', 15),
    ],

];
