<?php

return [

    // The Firebase service account. Replaced only by a super admin.
    'firebase_credentials' => base_path('config/firebase.json'),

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

    'stripe' => [
        'model'  => 'App\Models\User',
        'key'    => env('STRIPE_API_PUBLIC'),
        'secret' => env('STRIPE_API_SECRET'),
    ],

    // Self-hosted AI on this machine or network (Ollama). Server owners only; see AiManager.
    'ai' => [
        'allow_internal_base_url' => (bool) env('AI_ALLOW_INTERNAL_BASE_URL', false),
    ],

];
