<?php
declare(strict_types=1);

// Copy to backend/config.local.php and fill in real values.
// This file is outside backend/public and is ignored by Git.
return [
    'APP_ENV' => 'production',
    'APP_KEY' => 'generate-a-random-secret-of-at-least-32-bytes',
    'APP_TIMEZONE' => 'Europe/Moscow',
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_NAME' => 'replace-with-database-name',
    'DB_USER' => 'replace-with-database-user',
    'DB_PASSWORD' => 'replace-with-database-password',
    'SESSION_TTL_HOURS' => '720',
    'HOMEWORK_STORAGE_PATH' => '/absolute/private/path/subtext-homework',
    'SUPPORT_EMAIL_TO' => 'subtextschool@gmail.com',
    'SUPPORT_EMAIL_FROM' => 'no-reply@your-domain.example',
];
