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

    /*
    |--------------------------------------------------------------------------
    | Live Server API Configuration (for syncing data)
    |--------------------------------------------------------------------------
    |
    */
    'live_server' => [
        'url' => env('LIVE_SERVER_API_URL', 'https://malekalpizza.sufratalmalek.com/api/v1'),
        'token' => env('SYNC_API_TOKEN'),
        'timeout' => env('LIVE_SERVER_API_TIMEOUT', 30), // total request timeout in seconds
        'connect_timeout' => env('LIVE_SERVER_API_CONNECT_TIMEOUT', 10), // DNS/TCP connect timeout in seconds
        'retry_times' => env('LIVE_SERVER_API_RETRIES', 3), // total attempts, including the first request
        'retry_sleep' => env('LIVE_SERVER_API_RETRY_SLEEP', 1000), // milliseconds between attempts
        'verify_ssl' => env('LIVE_SERVER_API_VERIFY_SSL', true),
        'restaurant_id' => env('RESTAURANT_ID')
    ],

    /*
    |--------------------------------------------------------------------------
    | Sync API Configuration (for receiving sync data)
    |--------------------------------------------------------------------------
    | Configuration for validating incoming API sync requests on live server
    | Uses SYNC_API_TOKEN - same token name on both local and live servers
    |
    */
    'sync_api' => [
        'token' => env('SYNC_API_TOKEN'),
    ],

];
