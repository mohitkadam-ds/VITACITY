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
$contactName = trim((string) ($input['contact_name'] ?? ''));
$contactNumber = trim((string) ($input['contact_number'] ?? ''));
$relation = trim((string) ($input['relation'] ?? ''));
$priority = trim((string) ($input['priority'] ?? 'normal'));

if ($contactName === '' || $contactNumber === '') {
    sendError('Contact name and contact number are required.', 400);
}

try {
    $contactId = adminFetchOne('SELECT UUID() AS id')['id'];
    adminExec("INSERT INTO emergency_contacts (id, user_id, contact_name, contact_number, relation, priority) VALUES (:id, :user_id, :contact_name, :contact_number, :relation, :priority)", [
        'id' => $contactId,
        'user_id' => $currentUserId,
        'contact_name' => $contactName,
        'contact_number' => $contactNumber,
        'relation' => $relation ?: null,
        'priority' => $priority ?: 'normal',
    ]);

    adminExec("UPDATE users SET emergency_contact_name = :name, emergency_contact_phone = :phone, updated_at = NOW() WHERE id = :user_id", [
        'name' => $contactName,
        'phone' => $contactNumber,
        'user_id' => $currentUserId,
    ]);

    sendSuccess('Emergency contact added.', [
        'contact' => [
            'id' => $contactId,
            'name' => $contactName,
            'phone' => $contactNumber,
            'relation' => $relation ?: null,
            'priority' => $priority ?: 'normal',
        ],
    ], 201);
} catch (Throwable $e) {
    error_log('Add emergency contact error: ' . $e->getMessage());
    sendError('Failed to add emergency contact.', 500);
}
