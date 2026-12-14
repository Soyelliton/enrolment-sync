<?php

declare(strict_types=1);

return [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '5432',
    'database' => getenv('DB_NAME') ?: 'sync',
    'username' => getenv('DB_USER') ?: 'sync',
    'password' => getenv('DB_PASSWORD') ?: 'sync',
];