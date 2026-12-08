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

    // CloudOne VSDC Bridge agent, built by bridge/build.ps1 and served as a per-company installer.
    'vsdc_bridge' => [
        'binary' => env('VSDC_BRIDGE_BINARY', storage_path('app/private/vsdc-bridge/cloudone-vsdc-bridge.exe')),
    ],

    // ZRA Smart Invoice code lists (fetched from the VSDC into zra_codes).
    'zra' => [
        // Code class (cdCls) holding the credit note / refund reasons. When unset, the class
        // whose name mentions refunds or credit notes is used; until codes are synced, a built-in list.
        'refund_reason_class' => env('ZRA_REFUND_REASON_CLASS'),
    ],

];
