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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'paymob' => [
        'api_key' => env('PAYMOB_API_KEY'),
        'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
        'card_integration_id' => env('PAYMOB_CARD_INTEGRATION_ID'),
        'card_iframe_id' => env('PAYMOB_CARD_IFRAME_ID'),
        'fawry_integration_id' => env('PAYMOB_FAWRY_INTEGRATION_ID'),
        'vodafone_integration_id' => env('PAYMOB_VODAFONE_INTEGRATION_ID'),
        'etisalat_integration_id' => env('PAYMOB_ETISALAT_INTEGRATION_ID'),
        'orange_integration_id' => env('PAYMOB_ORANGE_INTEGRATION_ID'),
        'instapay_id' => env('PAYMOB_INSTAPAY_ID', '01000000000'),
    ],

    // Public barcode databases used to fill name + specs for unknown barcodes.
    // Open Food Facts asks for a User-Agent like "AppName/Version (contact-email)".
    'barcode_lookup' => [
        'user_agent' => env('BARCODE_LOOKUP_USER_AGENT', 'POSEnterprise/1.0'),
        'timeout' => (int) env('BARCODE_LOOKUP_TIMEOUT', 4),
        'eg_drugs_url' => env('EG_DRUGS_API_URL', 'https://eg-drugs-api.mahmoudfalous.workers.dev'),
        // Optional keyed databases — each is used only when its key is set, and only
        // after the free sources found nothing.
        'go_upc_key' => env('GO_UPC_API_KEY'),                 // go-upc.com — 500M+ products, paid
        'barcode_lookup_key' => env('BARCODE_LOOKUP_API_KEY'), // barcodelookup.com — paid
        'upcdatabase_key' => env('UPCDATABASE_API_KEY'),       // upcdatabase.org — free 100/day
        'ean_search_token' => env('EAN_SEARCH_TOKEN'),         // ean-search.org — 1.3B barcodes, paid
    ],

];
