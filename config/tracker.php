<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pending sync threshold
    |--------------------------------------------------------------------------
    |
    | A running session whose last heartbeat is older than this many seconds is
    | reported as "pending": the desktop app has gone quiet, so its running time
    | stops at the last heartbeat until the app comes back online and syncs.
    |
    | Keep it comfortably above the tracker's heartbeat interval:
    |   5 min heartbeat (trackers up to 6.0.0)  -> 420
    |   2 min heartbeat                          -> 270
    |   1 min heartbeat                          -> 150
    |
    */

    'pending_after_seconds' => (int) env('TRACKER_PENDING_AFTER_SECONDS', 420),

];
