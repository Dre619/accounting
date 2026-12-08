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
        // Which code class (cdCls) holds each list. When unset, the class whose name
        // mentions it is used (see App\Services\Vsdc\ZraCodeBook); until codes are fetched, built-in lists.
        'code_classes' => [
            'refund_reason' => env('ZRA_REFUND_REASON_CLASS', '32'),
            'payment_type'  => env('ZRA_PAYMENT_TYPE_CLASS', '07'),
            'quantity_unit' => env('ZRA_QUANTITY_UNIT_CLASS', '10'),
            'packing_unit'  => env('ZRA_PACKING_UNIT_CLASS', '17'),
            'country'       => env('ZRA_COUNTRY_CLASS', '05'),
        ],

        // ZRA's receipt check page that the QR code on a fiscal receipt opens; the VSDC's own
        // QR URL is used instead when its answer carries one. Production: set ZRA_RECEIPT_URL.
        'receipt_url' => env('ZRA_RECEIPT_URL', 'https://sandboxportal.zra.org.zm/common/link/ebm/receipt/indexEbmReceiptData?Data='),
    ],

];
