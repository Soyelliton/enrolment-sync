<?php

declare(strict_types=1);

header('Content-Type: application/json');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/health') {
    http_response_code(200);

    echo json_encode([
        'status' => 'ok',
        'service' => 'enrolment-sync-api',
    ]);

    exit;
}

http_response_code(404);

echo json_encode([
    'error' => 'Not found',
]);