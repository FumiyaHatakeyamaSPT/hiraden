<?php

return [
    'provision_user' => env('PROVISION_USER', 'maintenance'),
    'provision_password' => env('PROVISION_PASSWORD'),
    'public_registration' => env('PUBLIC_COMPANY_REGISTRATION', false),
    'export_concurrency' => env('INSPECTION_EXPORT_CONCURRENCY', 2),
    'alert_email' => env('INSPECTION_ALERT_EMAIL'),
    'backup_key' => env('INSPECTION_BACKUP_KEY'),
    'attachments_path' => storage_path('app/private'),
    'backup_path' => env('INSPECTION_BACKUP_PATH', storage_path('backups')),
    'dump_binary' => env('DB_DUMP_BINARY', 'mysqldump'),
];
