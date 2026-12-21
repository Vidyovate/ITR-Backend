<?php

// Allowed frontend origins come from FRONTEND_URLS (comma separated, no trailing slash needed).
// Example: FRONTEND_URLS=https://taxsaathi-sooty.vercel.app,https://taxsaathi-sigma.vercel.app,http://localhost:5173
$origins = array_values(array_unique(array_filter(array_map(
    fn ($o) => rtrim(trim($o), '/'),
    explode(',', (string) env('FRONTEND_URLS', 'https://taxsaathi-sooty.vercel.app,https://taxsaathi-sigma.vercel.app,http://localhost:5173,http://127.0.0.1:5173'))
))));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    // '*' is never used: only the listed frontends may call the API from a browser
    'allowed_origins' => array_values(array_filter($origins, fn ($o) => $o !== '*')),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Lang', 'X-Requested-With'],

    'exposed_headers' => ['Content-Disposition', 'Retry-After'],

    'max_age' => 3600,

    'supports_credentials' => false,
];
