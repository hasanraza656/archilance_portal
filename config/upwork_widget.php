<?php

/**
 * Inbox Glance: the Android widget that shows unread Upwork messages. Everything here is inert (the routes answer
 * 404 and the scheduler job does nothing) until UPWORK_WIDGET_ENABLED=true in .env.
 *
 *   UPWORK_WIDGET_ENABLED=true
 *   UPWORK_CONSUMER_KEY=...        (Upwork API key)
 *   UPWORK_CONSUMER_SECRET=...     (Upwork API secret; stays on the server, never in the phone app)
 *
 * Push to the phone: the widget's own Firebase project. Put its service-account key file at
 * storage/firebase/upwork-widget-firebase-key.json (or point UPWORK_WIDGET_FIREBASE_KEY at another path). If that file
 * is not there, the portal's normal Firebase key is used instead (then the widget's Android app must be in that project).
 */
return [
    'enabled' => filter_var(env('UPWORK_WIDGET_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'client_id' => env('UPWORK_CONSUMER_KEY'),
    'client_secret' => env('UPWORK_CONSUMER_SECRET'),
    'redirect_uri' => env('UPWORK_CALLBACK_URL', 'https://archilance.org/upwork/callback'),

    'firebase_key' => env('UPWORK_WIDGET_FIREBASE_KEY', storage_path('firebase/upwork-widget-firebase-key.json')),

    'token_url' => 'https://www.upwork.com/api/v3/oauth2/token',
    'graphql_url' => 'https://api.upwork.com/graphql',

    /** Seconds between checks of one person's Upwork inbox while their phone is in use. */
    'poll_seconds' => 60,
    /** If the phone has not asked for 3 days, check only this often (saves Upwork calls and battery pushes). */
    'idle_poll_seconds' => 900,
    /** After a permission/sign-in problem, try again this often (it fixes itself once Upwork enables messaging). */
    'blocked_poll_seconds' => 1800,
];
