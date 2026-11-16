<?php

/**
 * Daily problem reports from the desktop time tracker.
 *
 * Change who receives the report with TRACKER_ERROR_REPORT_EMAILS in .env (comma separated), for example
 *   TRACKER_ERROR_REPORT_EMAILS=one@example.com,two@example.com
 * Set TRACKER_ERROR_REPORT_ENABLED=false to stop the emails (reports are still stored).
 */
return [
    'enabled' => filter_var(env('TRACKER_ERROR_REPORT_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'TRACKER_ERROR_REPORT_EMAILS',
        'ranahasanraza24@gmail.com,mubeennoor100@gmail.com'
    ))))),

    /** Stored reports older than this many days are deleted by the nightly job. */
    'keep_days' => 60,
];
