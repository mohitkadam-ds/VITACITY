<?php
/**
 * VITACITY - AI Action Endpoint
 * POST /api/ai/act
 * Body: { "zone_id": "Z1" }
 */

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/../admin/bootstrap.php';
require_once __DIR__ . '/../ai_engine.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJSON(['error' => 'Method not allowed'], 405);
}

$input = getJSONInput();
$zoneId = $input['zone_id'] ?? null;

if (!$zoneId) {
    sendJSON(['error' => 'zone_id required in request body'], 400);
}

// Call ACTION agent to take autonomous actions
$result = UrbanNervousSystem::act($zoneId);

sendJSON($result);
?>