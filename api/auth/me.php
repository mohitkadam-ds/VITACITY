<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendError('Method not allowed.', 405);
}

$user = vitacityRequireUser();
sendSuccess('Session is active.', [
    'user' => vitacityUserPayload($user),
]);
