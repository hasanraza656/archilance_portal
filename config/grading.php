<?php

return [
    // People who are never shown the grading pop-ups (weekly evaluation, bi-weekly manager rating, daily intern rating),
    // in the web portal and in the desktop tracker. Comma separated user ids; set GRADING_EXEMPT_USER_IDS in .env to change.
    'exempt_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('GRADING_EXEMPT_USER_IDS', '157'))))),
];
