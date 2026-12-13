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

    'community_sms' => [
    'username' => env('COMMUNITY_SMS_USERNAME'),
    'password' => env('COMMUNITY_SMS_PASSWORD'),
    'sender'   => env('COMMUNITY_SMS_SENDER'),
    'url'      => 'https://app.community-ads.net/SendSMSAPI/api/SMSSender/SendSMS',
    'sandbox_mode' => env('SMS_SANDBOX_MODE', false),
    'otp_ip_max_attempts' => (int) env('OTP_IP_MAX_ATTEMPTS', 10),
    ],

];
