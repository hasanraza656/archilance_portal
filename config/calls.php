<?php

/**
 * Video calls. Everything is off until CALLS_ENABLED=true and the keys below are filled in (see other/video call/).
 * The media itself runs on the call server (LiveKit); the portal only creates rooms, hands out join tokens,
 * rings people and remembers recordings.
 */
return [
    'enabled' => env('CALLS_ENABLED', false),

    'max_participants' => (int) env('CALLS_MAX_PARTICIPANTS', 80),
    'ring_seconds' => (int) env('CALLS_RING_SECONDS', 45),

    // Record calls when two or more people are in them. Set CALLS_RECORD=false to switch recording off everywhere.
    'record' => env('CALLS_RECORD', true),

    'livekit' => [
        'url' => env('LIVEKIT_URL'),         // wss://meet.archilens.co (what browsers connect to)
        'api_url' => env('LIVEKIT_API_URL'), // https://meet.archilens.co (what this backend calls); defaults to url with https
        'key' => env('LIVEKIT_API_KEY'),
        'secret' => env('LIVEKIT_API_SECRET'),
    ],

    'signal' => [
        'url' => env('CALLS_SIGNAL_URL'),          // wss://meet.archilens.co/signal (browsers and the tracker)
        'api_url' => env('CALLS_SIGNAL_API_URL'),  // https://meet.archilens.co/signal (backend -> signalling)
        'jwt_secret' => env('CALLS_SIGNAL_JWT_SECRET'),
        'internal_secret' => env('CALLS_SIGNAL_INTERNAL_SECRET'),
    ],

    // Shared secret the recorder agent on the call server sends when it asks for an upload link.
    'recorder_secret' => env('CALLS_RECORDER_SECRET'),

    // Where recordings are stored in OneDrive (only used when CALLS_RECORDING_STORE=onedrive, and for older recordings).
    'onedrive_folder' => env('CALLS_ONEDRIVE_FOLDER', 'Archilance/Meetings'),

    // Where NEW recordings are kept. "vps" (default): on the call server itself for a limited time, played and downloaded
    // straight from there through short-lived signed links. "onedrive": the earlier behaviour.
    'recording' => [
        'store' => env('CALLS_RECORDING_STORE', 'vps'),
        'retention_days' => (int) env('CALLS_RECORDING_DAYS', 30),
        // Public address of the recordings on the call server (nginx forwards /rec/ to the recorder agent). Defaults to
        // https://<call server host>/rec
        'base_url' => env('CALLS_RECORDING_URL'),
        // Signs the links and authorises deleting a file. Defaults to the recorder secret.
        'secret' => env('CALLS_RECORDING_SECRET'),
        'link_minutes' => (int) env('CALLS_RECORDING_LINK_MINUTES', 120),
    ],

    // People without an Archilance account may join a meeting link by giving a name. CALLS_GUESTS=false turns it off.
    'guests' => [
        'enabled' => filter_var(env('CALLS_GUESTS', true), FILTER_VALIDATE_BOOLEAN),
        // a scheduled meeting opens for everyone this many minutes before it starts (the host can always enter)
        'open_before_min' => (int) env('CALLS_OPEN_BEFORE_MIN', 15),
    ],

    // Public address of the portal (the app is served from the site root); the tracker and the emails open links here.
    'portal_url' => env('CALLS_PORTAL_URL', 'https://archilance.org'),
];
