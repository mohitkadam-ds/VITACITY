<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/require_auth.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

function vitacityResolveComplaintSlotId(PDO $db, string $zoneId, string $rawSlotId): ?string
{
    $slotInput = trim($rawSlotId);
    if ($slotInput === '' || $zoneId === '' || !adminTableExists($db, 'parking_slots')) {
        return null;
    }

    // Accept exact slot IDs like Z1-S014.
    $direct = adminFetchOne($db, 'SELECT id FROM parking_slots WHERE id = :id AND zone_id = :zone_id LIMIT 1', [
        'id' => $slotInput,
        'zone_id' => $zoneId,
    ]);
    if ($direct) {
        return (string) $direct['id'];
    }

    // Accept human input like "14", "S14", "A-14", or "Z1-S014" and map by zone+slot_number.
    $slotNumber = null;
    if (preg_match('/^Z\d+\-S(\d{1,3})$/i', $slotInput, $matches) === 1) {
        $slotNumber = (int) $matches[1];
    } elseif (preg_match('/^[A-Za-z][\-_]?(\d{1,3})$/', $slotInput, $matches) === 1) {
        $slotNumber = (int) $matches[1];
    } elseif (preg_match('/^S?(\d{1,3})$/i', $slotInput, $matches) === 1) {
        $slotNumber = (int) $matches[1];
    }

    if ($slotNumber === null || $slotNumber <= 0) {
        return null;
    }

    $mapped = adminFetchOne($db, 'SELECT id FROM parking_slots WHERE zone_id = :zone_id AND slot_number = :slot_number LIMIT 1', [
        'zone_id' => $zoneId,
        'slot_number' => $slotNumber,
    ]);

    return $mapped ? (string) $mapped['id'] : null;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    sendSuccess('Complaints endpoint is available.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendError('Method not allowed.', 405);
}

$input = getJSONInput();
if (!$input) {
    $input = $_POST;
}

$zoneId = trim((string) ($input['zone_id'] ?? ($input['zone'] ?? '')));
$title = trim((string) ($input['title'] ?? ''));
$description = trim((string) ($input['description'] ?? ''));
$type = trim((string) ($input['type'] ?? ''));
$slotInput = trim((string) ($input['slot_id'] ?? ''));
$priority = trim((string) ($input['priority'] ?? 'Medium'));


if ($zoneId === '' || $title === '' || $description === '' || $type === '') {
    sendError('Invalid input.', 400);
}

$zone = adminFetchOne($db, 'SELECT id FROM zones WHERE id = :id LIMIT 1', ['id' => $zoneId]);
if (!$zone) {
    sendError('Invalid zone.', 400);
}

$resolvedSlotId = vitacityResolveComplaintSlotId($db, $zoneId, $slotInput);
if ($slotInput !== '' && $resolvedSlotId === null) {
    error_log('Complaint slot mapping warning [api/complaints.php]: unresolved slot input "' . $slotInput . '" for zone ' . $zoneId . '. Continuing with null slot_id.');
}

$complaintId = adminGenerateUuid($db);
$complaintCode = 'CMP-' . strtoupper(substr(md5(uniqid('', true)), 0, 8));

try {
    adminExec($db, "
        INSERT INTO complaints (
            id, complaint_code, user_id, zone_id, slot_id, type, title, description, priority, status, created_at, updated_at
        ) VALUES (
            :id, :complaint_code, :user_id, :zone_id, :slot_id, :type, :title, :description, :priority, 'open', NOW(), NOW()
        )
    ", [
        'id' => $complaintId,
        'complaint_code' => $complaintCode,
        'user_id' => $currentUserId,
        'zone_id' => $zoneId,
        'slot_id' => $resolvedSlotId,
        'type' => $type,
        'title' => $title,
        'description' => $description,
        'priority' => $priority,
    ]);

    adminExec($db, 'UPDATE users SET reward_points = reward_points + 5, updated_at = NOW() WHERE id = :user_id', [
        'user_id' => $currentUserId,
    ]);

    adminCreateAlert(
        $db,
        'complaint_created',
        'New citizen complaint',
        sprintf('%s submitted a %s complaint for zone %s.', $complaintCode, $type, $zoneId),
        in_array(strtolower($priority), ['high', 'critical'], true) ? 'high' : 'medium',
        $complaintId,
        $zoneId,
        'complaints',
        'complaint_created:' . $complaintId,
        [
            'complaint_code' => $complaintCode,
            'priority' => $priority,
            'title' => $title,
            'slot_id' => $resolvedSlotId,
        ]
    );

    sendSuccess('Complaint filed successfully.', [
        'complaint' => [
            'complaint_id' => $complaintId,
            'complaint_code' => $complaintCode,
            'reward_points_earned' => 5,
            'slot_id' => $resolvedSlotId,
        ],
    ]);
} catch (Throwable $e) {
    error_log('Complaint error [api/complaints.php]: ' . $e->getMessage());
    sendError('Error filing complaint.', 500);
}