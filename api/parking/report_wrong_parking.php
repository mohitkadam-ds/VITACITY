<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/user_qr.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendError('POST required.', 405);
}

$input = getJSONInput();
$reportedUserId = trim((string) ($input['reported_user_id'] ?? ''));
$qrCode = trim((string) ($input['qr_code'] ?? ($input['token'] ?? '')));
$slotId = trim((string) ($input['slot_id'] ?? ''));
$reason = trim((string) ($input['reason'] ?? ''));

if ($reason === '') {
    sendError('Reason is required.', 400);
}

if ($reportedUserId === '' && $qrCode !== '') {
    $normalized = vitacityNormalizeUserQrToken($qrCode);
    $qrRow = adminFetchOne('SELECT user_id FROM user_qr WHERE qr_token = :token LIMIT 1', ['token' => $normalized]);
    if ($qrRow) {
        $reportedUserId = (string) $qrRow['user_id'];
    } else {
        $vehicleRow = adminFetchOne('SELECT user_id FROM vehicles WHERE qr_code = :qr LIMIT 1', ['qr' => $normalized]);
        $reportedUserId = (string) ($vehicleRow['user_id'] ?? '');
    }
}

if ($reportedUserId === '') {
    sendError('Unable to resolve the reported vehicle owner.', 400);
}
if ($reportedUserId === $currentUserId) {
    sendError('You cannot report your own vehicle.', 400);
}

try {
    $reportId = adminGenerateUuid($db);
    $zoneId = null;
    if ($slotId !== '') {
        $slot = adminFetchOne($db, 'SELECT zone_id FROM parking_slots WHERE id = :slot_id LIMIT 1', ['slot_id' => $slotId]);
        $zoneId = $slot['zone_id'] ?? null;
    }

    adminExec($db, "INSERT INTO parking_reports (id, reported_user_id, reported_by, slot_id, reason, status, created_at, updated_at) VALUES (:id, :reported_user_id, :reported_by, :slot_id, :reason, 'open', NOW(), NOW())", [
        'id' => $reportId,
        'reported_user_id' => $reportedUserId,
        'reported_by' => $currentUserId,
        'slot_id' => $slotId !== '' ? $slotId : null,
        'reason' => $reason,
    ]);

    adminCreateAlert(
        $db,
        'parking_report',
        'Citizen parking report',
        sprintf('Wrong parking reported for slot %s.', $slotId !== '' ? $slotId : 'unknown'),
        'medium',
        $reportId,
        $zoneId,
        'parking_reports',
        'parking_report:' . $reportId,
        [
            'reported_user_id' => $reportedUserId,
            'reported_by' => $currentUserId,
            'reason' => $reason,
        ]
    );

    sendSuccess('Report submitted successfully.', [
        'report_id' => $reportId,
    ], 201);
} catch (Throwable $e) {
    error_log('Parking report error: ' . $e->getMessage());
    sendError('Failed to submit report.', 500);
}
