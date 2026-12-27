<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (!in_array(($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['POST', 'GET'], true)) {
    sendError('Method not allowed.', 405);
}

vitacityClearUserSession(true);
sendSuccess('Logged out successfully.');
