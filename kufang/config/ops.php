<?php

return [
    'release' => env('KUFANG_OPS_RELEASE'),
    'token_file' => env('KUFANG_OPS_STATUS_TOKEN_FILE'),
    'backup_status_file' => env('KUFANG_OPS_BACKUP_STATUS_FILE'),
    'restore_marker_file' => env('KUFANG_OPS_RESTORE_MARKER_FILE'),
    'web_storage_ready' => env('KUFANG_OPS_WEB_STORAGE_READY'),
    'db_disk_path' => env('KUFANG_OPS_DB_DISK_PATH'),
    'repository_disk_path' => env('KUFANG_OPS_REPOSITORY_DISK_PATH'),
];
