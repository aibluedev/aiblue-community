<?php

return [
    // Fixed official providers only. Provision secrets through the operator's
    // environment/secret manager; never through catalog or browser props.
    'google_drive' => [
        'client_id' => env('CONNECTORS_GOOGLE_CLIENT_ID'),
        'client_secret' => env('CONNECTORS_GOOGLE_CLIENT_SECRET'),
    ],
    'github' => [
        'client_id' => env('CONNECTORS_GITHUB_APP_CLIENT_ID'),
        'client_secret' => env('CONNECTORS_GITHUB_APP_CLIENT_SECRET'),
        'app_slug' => env('CONNECTORS_GITHUB_APP_SLUG'),
    ],
];
