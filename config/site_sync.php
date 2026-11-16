<?php

/*
 * Shared secret for the read-only staff roster the public website (archilance.net) reads.
 * Leave SITE_SYNC_KEY empty to keep the endpoint switched off (it then answers 404).
 */
return [
    'key' => env('SITE_SYNC_KEY', ''),
];
