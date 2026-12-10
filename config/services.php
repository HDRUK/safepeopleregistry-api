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
    'keycloak' => [
        'client_id' => env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
        'redirect_uri' => env('KEYCLOAK_REDIRECT_URL'),
        'redirect' => env('KEYCLOAK_REDIRECT_URL'),
        'base_url' => env('KEYCLOAK_BASE_URL'),
        'realms' => env('KEYCLOAK_REALM'),
    ],
    // HDR UK Data Access Module (docs/INTEGRATIONS/DATA_ACCESS_MODULE.md). Researchers
    // complete data access requests for their projects in it. Read by the
    // DAM SDK's service provider (packages/data-access-module-sdk).
    'dam' => [
        'url' => env('DAM_API_URL'),
        'client_id' => env('DAM_CLIENT_ID'),
        'secret' => env('DAM_CLIENT_SECRET'),
        // The DAM tenant SPR uses, and the DAM web app (for custodian set-up;
        // may contain {tenant}).
        'tenant' => env('DAM_TENANT', 'spr'),
        'web_url' => env('DAM_WEB_URL'),
    ],
];
