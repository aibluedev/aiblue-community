<?php

// Code/catalog are signed image inputs. Rights are separate private host inputs.
// Community has no commercial code, issuer, license or implicit Core rights.
return [
    'compiled' => [],
    // Explicit operator preparation; tenant licenses never enable the installation globally.
    'tenant_billing_enabled' => env('AIBLUE_BILLING_TENANT_LICENSES', false),
    'rights' => [],
    'rights_directory' => env('AIBLUE_MODULE_RIGHTS_DIRECTORY'),
    'issuer_key' => env('AIBLUE_MODULE_ISSUER_KEY'),
    'issuer_sha256' => env('AIBLUE_MODULE_ISSUER_SHA256'),
    'commerce_origin' => env('AIBLUE_OFFICIAL_COMMERCE_ORIGIN'),
    'commerce_catalog_mode' => env('AIBLUE_OFFICIAL_COMMERCE_CATALOG_MODE'),
    'billing_sandbox_offer' => env('AIBLUE_OFFICIAL_BILLING_SANDBOX_OFFER'),
    'delivery_key_file' => env('AIBLUE_INSTALLATION_DELIVERY_KEY_FILE'),
];
