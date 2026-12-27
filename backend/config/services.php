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

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'api_base_url' => env('TELEGRAM_API_BASE_URL', 'https://api.telegram.org'),
        'timeout' => (int) env('TELEGRAM_TIMEOUT', 15),
    ],

    'nvidia' => [
        'key' => env('NVIDIA_API_KEY'),
        'base_url' => env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'),
        'model' => env('NVIDIA_MODEL', 'nvidia/nemotron-3.5-lightning-30b-a3b'),
        'vision_model' => env('NVIDIA_VISION_MODEL', 'nvidia/nemotron-3.5-super-vl-120b-a12b'),
        'vision_fallback_models' => array_values(array_filter(array_map(
            static fn (string $model): string => trim($model),
            explode(',', (string) env('NVIDIA_VISION_FALLBACK_MODELS', 'thinkingmachines/inkling-2-mini,thinkingmachines/inkling-2-small')),
        ))),
        'ocr_driver' => env('VEHICLE_OCR_DRIVER', 'auto'),
        'transcription_model' => env('NVIDIA_TRANSCRIPTION_MODEL', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning'),
        'transcription_language' => env('NVIDIA_TRANSCRIPTION_LANGUAGE', 'es'),
        'transcription_timeout' => (int) env('NVIDIA_TRANSCRIPTION_TIMEOUT', 60),
        'transcription_max_seconds' => (int) env('NVIDIA_TRANSCRIPTION_MAX_SECONDS', 120),
        'enable_thinking' => (bool) env('NVIDIA_ENABLE_THINKING', false),
        'timeout' => (int) env('NVIDIA_TIMEOUT', 60),
        'vision_timeout' => (int) env('NVIDIA_VISION_TIMEOUT', 25),
    ],

];
