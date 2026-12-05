<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'lithic' => [
        'key' => env('LITHIC_API_KEY'),
        'webhook_secret' => env('LITHIC_WEBHOOK_SECRET'),
        'base_url' => env('LITHIC_BASE_URL', 'https://sandbox.lithic.com/v1'),
    ],

    'increase' => [
        'key' => env('INCREASE_API_KEY'),
        'webhook_secret' => env('INCREASE_WEBHOOK_SECRET'),
        'base_url' => env('INCREASE_BASE_URL', 'https://sandbox.increase.com'),
        // Optional. Without it the first active account number is used.
        'account_number_id' => env('INCREASE_ACCOUNT_NUMBER_ID'),
    ],

];
