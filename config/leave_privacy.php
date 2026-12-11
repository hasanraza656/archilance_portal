<?php

/*
| People whose leave requests only admins may see or be told about (no executive, manager or teammate).
| Default: 206 = Laraib Ijaz, the HR team lead. Change with LEAVE_ADMIN_ONLY_USER_IDS=206,123 in .env.
*/
return [
    'admin_only_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('LEAVE_ADMIN_ONLY_USER_IDS', '206'))))),
];
