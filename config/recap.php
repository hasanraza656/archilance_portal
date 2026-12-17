<?php

return [
    // "Recap 2026": the yearly look-back story shown to staff on their dashboard.
    // On by default, but in TEST MODE for user 58 only (see below). Set RECAP_ENABLED=false in .env to switch it off. The page and the endpoint do nothing for anyone while it is off.
    'enabled' => (bool) env('RECAP_ENABLED', true),

    // TEST MODE. A comma separated list of user ids (RECAP_TEST_USER_IDS=1,12). While this list is not empty,
    // ONLY these people get the recap (whatever their role); everybody else sees nothing at all.
    // Default is 58. Set RECAP_TEST_USER_IDS= (empty) in .env to open the recap to every eligible employee.
    'test_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('RECAP_TEST_USER_IDS', '58'))))),

    // The year the recap covers.
    'year' => (int) env('RECAP_YEAR', 2026),

    // Who is eligible (besides test users): worked time must start at least this many days ago ...
    'min_tenure_days' => (int) env('RECAP_MIN_TENURE_DAYS', 30),
    // ... and they must have at least this many tracked hours in the year (so an empty recap is never shown).
    'min_hours' => (float) env('RECAP_MIN_HOURS', 10),

    // Roles that get it for everyone (3 employee incl. managers/executives/interns, 6 supervisor, 7 executive).
    'roles' => [3, 6, 7],

    // The numbers are cached per person for this many minutes (0 = no cache, handy while testing).
    'cache_minutes' => (int) env('RECAP_CACHE_MINUTES', 30),
];
