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

    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
        'absensi_chat_id' => env('TELEGRAM_ABSENSI_CHAT_ID', '-5232586927'),
        'kunjungan_chat_id' => env('TELEGRAM_KUNJUNGAN_CHAT_ID', '-5232586927'),
        'logistik_chat_id' => env('TELEGRAM_LOGISTIK_CHAT_ID', ''),
        'backup_chat_id' => env('TELEGRAM_BACKUP_CHAT_ID', '-5232586927'),
        'error_chat_id' => env('TELEGRAM_ERROR_CHAT_ID', '-5232586927'),
    ],

    'hari_libur' => [
        'url' => env('HARI_LIBUR_API_URL', 'https://app.opica.id/api-libur/api'),
    ],

];
