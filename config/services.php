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

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    // Vertex AI (Qol Gazar Assistant)
    'vertex_ai' => [
        'project_id' => env('VERTEX_PROJECT_ID', 'fast-order-505012'),
        'location' => env('VERTEX_LOCATION', 'global'),
        'model' => env('VERTEX_MODEL_NAME', 'gemini-2.5-flash'),
        'fallback_model' => env('VERTEX_FALLBACK_MODEL_NAME', 'gemini-2.5-flash'),
        'fallback_locations' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('VERTEX_FALLBACK_LOCATIONS', 'us-central1,europe-west4'))
        ))),
        'credentials_path' => env('VERTEX_CREDENTIALS_PATH', 'storage/app/private/google-vertex.json'),
    ],

];
