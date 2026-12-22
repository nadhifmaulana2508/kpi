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

    'sso' => [
        'base_url' => env('URL_SSO'),
        'issuer' => env('SSO_ISSUER'),
        'app' => env('APP'),
        'app_token' => env('TOKEN_APP'),
        'login_type' => env('SSO_LOGIN_TYPE', 'prod'),
        'ca_bundle' => env('SSO_CA_BUNDLE') ?: base_path('certs/sso-ca-bundle.pem'),
    ],

    'simpeg' => [
        'base_url' => env('SIMPEG_API_BASE_URL', env('URL_SSO')),
        'app' => env('SIMPEG_API_APP', env('APP')),
        'app_token' => env('SIMPEG_API_TOKEN', env('TOKEN_APP')),
        'ca_bundle' => env('SIMPEG_API_CA_BUNDLE') ?: (env('SSO_CA_BUNDLE') ?: base_path('certs/sso-ca-bundle.pem')),
    ],

];
