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
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Traductor LibreTranslate usado por la biblioteca virtual.
    'libretranslate' => [
        'url' => env('LIBRETRANSLATE_URL', 'http://localhost:5001'),
        'api_key' => env('LIBRETRANSLATE_API_KEY'),
        'timeout' => (int) env('LIBRETRANSLATE_TIMEOUT', 30),
    ],

    // E-utilities de NCBI (PubMed y PMC). La clave es opcional: sin ella
    // NCBI permite 3 peticiones por segundo; con ella, 10.
    'ncbi' => [
        'api_key' => env('NCBI_API_KEY'),
    ],

];
