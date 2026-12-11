<?php

/**
 * Archilens, the Revit add-in. Everything the add-in talks to is 404 until ARCHILENS_ENABLED=true.
 * The admin page and the DB tables work as soon as the "archilens_addin" database update is applied.
 */
return [
    'enabled' => env('ARCHILENS_ENABLED', false),

    // Where the browser page that approves a sign-in lives (the React app route /archilens/connect).
    'connect_url' => env('ARCHILENS_CONNECT_URL'),

    'device_code_ttl' => 600,        // seconds a sign-in code is valid
    'poll_interval' => 3,            // seconds the add-in must wait between polls
    'access_ttl' => 3600,            // 1 hour
    'refresh_ttl_days' => 30,

    // Shared secret with the AI gateway on the VPS (it sends it as a Bearer token). Never sent to the add-in.
    'gateway_secret' => env('ARCHILENS_GATEWAY_SECRET'),
    // Public address of that gateway; handed to the add-in in /client-config.
    'gateway_url' => env('ARCHILENS_GATEWAY_URL'),

    // Defaults for the settings an admin can change on the admin page.
    'defaults' => [
        'enabled' => true,
        'default_monthly_families' => 20,
        'min_supported_version' => '0.0.0',
        'latest_version' => '0.0.0',
        'download_url' => '',
        'message' => '',
        'allowed_models' => [],   // empty = any model
    ],

    // US dollars per 1 million tokens [input, output]. Used when the gateway does not report a cost.
    // Edit to match the provider's price list; "default" covers any model not listed.
    'prices' => [
        'anthropic' => [
            'default' => [3.0, 15.0],
        ],
        'openai' => [
            'default' => [2.5, 10.0],
        ],
    ],
];
