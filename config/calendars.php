<?php

/**
 * Calendar sync (Google Calendar and Outlook). A person connects their own calendar in Profile > Calendars and chooses
 * what is added to it (interviews, job and task due dates, approved leave). Nothing happens until an admin fills in
 * the keys below, and until then the Connect buttons say it is not set up yet.
 *
 * Redirect address to register with Google and Microsoft: <backend address>/api/calendar/callback/google and
 * /api/calendar/callback/outlook  (see other/hiring module/CALENDAR_SETUP.md).
 */
return [
    'enabled' => env('CALENDAR_SYNC_ENABLED', true),

    // The backend's public address, used to build the redirect addresses. Defaults to APP_URL.
    'redirect_base' => env('CALENDAR_REDIRECT_BASE'),

    'google' => [
        'client_id' => env('GOOGLE_CALENDAR_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'),
    ],

    'outlook' => [
        'client_id' => env('MS_CALENDAR_CLIENT_ID'),
        'client_secret' => env('MS_CALENDAR_CLIENT_SECRET'),
        'tenant' => env('MS_CALENDAR_TENANT', 'common'),
    ],
];
