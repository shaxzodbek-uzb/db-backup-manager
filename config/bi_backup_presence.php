<?php

/** No implicit connection, database, plan or credential. Set one fixed binding per installation. */
return [
    'organization_id' => env('BLAZE_BI_BACKUP_ORGANIZATION_ID'),
    'binding' => env('BLAZE_BI_BACKUP_BINDING'),
    'key_id' => env('BLAZE_BI_BACKUP_KEY_ID'),
    'key' => env('BLAZE_BI_BACKUP_KEY'),
    'previous_key_id' => env('BLAZE_BI_BACKUP_PREVIOUS_KEY_ID'),
    'previous_key' => env('BLAZE_BI_BACKUP_PREVIOUS_KEY'),
    'previous_until' => env('BLAZE_BI_BACKUP_PREVIOUS_UNTIL'),
    'connection_id' => env('BLAZE_BI_BACKUP_CONNECTION_ID'),
    'plan_id' => env('BLAZE_BI_BACKUP_PLAN_ID'),
    'database' => env('BLAZE_BI_BACKUP_DATABASE'),
];
