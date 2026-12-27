<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (!in_array(($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['POST', 'DELETE'], true)) {
    sendError('POST required.', 405);
}

$input = getJSONInput();
$contactId = trim((string) ($input['contact_id'] ?? ($_GET['contact_id'] ?? '')));

if ($contactId === '') {
    sendError('Contact ID is required.', 400);
}

try {
    $existing = adminFetchOne("SELECT id FROM emergency_contacts WHERE id = :id AND user_id = :user_id LIMIT 1", [
        'id' => $contactId,
        'user_id' => $currentUserId,
    ]);

    if (!$existing) {
        sendError('Contact not found.', 404);
    }

    adminExec('DELETE FROM emergency_contacts WHERE id = :id', [
        'id' => $contactId,
    ]);

    $latest = adminFetchOne('SELECT contact_name, contact_number FROM emergency_contacts WHERE user_id = :user_id ORDER BY created_at DESC LIMIT 1', [
        'user_id' => $currentUserId,
    ]);

    adminExec('UPDATE users SET emergency_contact_name = :name, emergency_contact_phone = :phone, updated_at = NOW() WHERE id = :user_id', [
        'name' => $latest['contact_name'] ?? null,
        'phone' => $latest['contact_number'] ?? null,
        'user_id' => $currentUserId,
    ]);

    sendSuccess('Emergency contact deleted.');
} catch (Throwable $e) {
    error_log('Delete emergency contact error: ' . $e->getMessage());
    sendError('Failed to delete emergency contact.', 500);
}
