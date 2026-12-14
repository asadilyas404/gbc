<?php

$config = [];

// Meta/Facebook WhatsApp Business API Configuration (if needed)
$config = [
    'whatsapp_mode' => env('WHATSAPP_MODE' , NULL),
    'verify_token' => env('VERIFY_TOKEN' , NULL),
    'webhook_app_secret' => env('WHATSAPP_APP_SECRET', NULL),
    'whatsapp_phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID' , NULL),
    'whatsapp_token'   => env('WHATSAPP_TOKEN' , NULL),
    'whatsapp_api_version'  => env('WHATSAPP_API_VERSION', 'v20.0'),

    // The same Meta template name must have both en_US and ar translations.
    'location_request_template' => env('WHATSAPP_LOCATION_REQUEST_TEMPLATE', 'malek_location_request'),
    // The currently approved Meta template translation is Arabic (ar).
    // Keep the English-page fallback on Arabic until an en_US translation is approved.
    'location_request_language_en' => env('WHATSAPP_LOCATION_REQUEST_LANGUAGE_EN', 'ar'),
    'location_request_language_ar' => env('WHATSAPP_LOCATION_REQUEST_LANGUAGE_AR', 'ar'),
    'location_request_expiry_minutes' => (int) env('WHATSAPP_LOCATION_REQUEST_EXPIRY_MINUTES', 30),
];

// WhatsApp Intelligent API Configuration
$config['intelligent'] = [
    'api_url' => env('WHATSAPP_INTELLIGENT_API_URL', 'http://whatsintelligent.com/api/create-message'),
    'appkey' => env('WHATSAPP_INTELLIGENT_APPKEY', ''),
    'authkey' => env('WHATSAPP_INTELLIGENT_AUTHKEY', ''),
    'sandbox' => env('WHATSAPP_INTELLIGENT_SANDBOX', 'false'),
];

return $config;

