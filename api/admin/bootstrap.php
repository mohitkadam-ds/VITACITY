<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../../private/includes/auth.php';

$requiredRoles = $requiredRoles ?? adminAllRoles();
adminRequireAccess($requiredRoles, true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    adminRequireCsrf(true);
}

$adminId = $_SESSION['admin_id'] ?? null;
$adminRole = adminCurrentRole();
