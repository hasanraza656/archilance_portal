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

    // Where recordings are stored in OneDrive.
    'onedrive_folder' => env('CALLS_ONEDRIVE_FOLDER', 'Archilance/Meetings'),

    // Public address of the portal (the app is served from the site root); the tracker and the emails open links here.
    'portal_url' => env('CALLS_PORTAL_URL', 'https://archilance.org'),
];
