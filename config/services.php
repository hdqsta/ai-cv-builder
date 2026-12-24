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

    'cv_export' => [
        // Folder tujuan salinan PDF untuk /tailoring/{id}/pdf?save=nama
        'save_dir' => env('CV_SAVE_DIR', 'C:\Users\User\job-hunt\pdf'),
        // Peringatan bila PDF lebih besar dari ini (byte) atau lebih dari N halaman
        'max_bytes' => 1048576,
        'max_pages' => 2,
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY') ?: env('GEMINI_API_KEY_1'),
        // Key cadangan opsional: GEMINI_API_KEY_2 dan GEMINI_API_KEY_3 di .env. Dipakai bergantian saat retry.
        'keys' => array_values(array_unique(array_filter([env('GEMINI_API_KEY'), env('GEMINI_API_KEY_1'), env('GEMINI_API_KEY_2'), env('GEMINI_API_KEY_3')]))),
        'model' => env('GEMINI_MODEL', 'gemini-3.1-flash-lite'),
        'tailoring_model' => env('GEMINI_TAILORING_MODEL', env('GEMINI_MODEL', 'gemini-3.1-flash-lite')),
        'scoring_model' => env('GEMINI_SCORING_MODEL', env('GEMINI_MODEL', 'gemini-3.1-flash-lite')),
        // Tried in order when the chosen model stays 503/429/timeout after its retries. Comma separated.
        'fallback_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('GEMINI_FALLBACK_MODELS', ''))))),
    ],

];
