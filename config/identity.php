<?php

return [
    // Trusted deployment configuration, never Host / forwarded-host / return_to.
    'origin' => env('IDENTITY_ORIGIN', env('APP_URL', 'http://localhost:8081')),
    'origins' => ['http://localhost:8081', 'https://app.aiblue.dev'],
];
