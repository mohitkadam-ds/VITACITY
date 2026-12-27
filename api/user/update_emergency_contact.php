<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendError('POST required.', 405);
}

$input = getJSONInput();
$contactId = trim((string) ($input['contact_id'] ?? ''));
$contactName = trim((string) ($input['contact_name'] ?? ''));
$contactNumber = trim((string) ($input['contact_number'] ?? ''));
$relation = trim((string) ($input['relation'] ?? ''));
$priority = trim((string) ($input['priority'] ?? 'normal'));

if ($contactId === '' || $contactName === '' || $contactNumber === '') {
    sendError('Contact ID, name, and number are required.', 400);
}

try {
    $existing = adminFetchOne("SELECT id FROM emergency_contacts WHERE id = :id AND user_id = :user_id LIMIT 1", [
        'id' => $contactId,
        'user_id' => $currentUserId,
    ]);

    if (!$existing) {
        sendError('Contact not found.', 404);
    }

    adminExec("UPDATE emergency_contacts SET contact_name = :contact_name, contact_number = :contact_number, relation = :relation, priority = :priority, updated_at = NOW() WHERE id = :id", [
        'contact_name' => $contactName,
        'contact_number' => $contactNumber,
        'relation' => $relation ?: null,
        'priority' => $priority ?: 'normal',
        'id' => $contactId,
    ]);

    adminExec("UPDATE users SET emergency_contact_name = :name, emergency_contact_phone = :phone, updated_at = NOW() WHERE id = :user_id", [
        'name' => $contactName,
        'phone' => $contactNumber,
        'user_id' => $currentUserId,
    ]);

    sendSuccess('Emergency contact updated.', [
        'contact' => [
            'id' => $contactId,
            'name' => $contactName,
            'phone' => $contactNumber,
            'relation' => $relation ?: null,
            'priority' => $priority ?: 'normal',
        ],
    ]);
} catch (Throwable $e) {
    error_log('Update emergency contact error: ' . $e->getMessage());
    sendError('Failed to update emergency contact.', 500);
}
