<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

$currentUser = vitacityRequireUser();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendError('GET required.', 405);
}

try {
    $contacts = adminFetchAll("SELECT id, contact_name, contact_number, relation, priority, created_at FROM emergency_contacts WHERE user_id = :user_id ORDER BY created_at DESC", [
        'user_id' => $currentUser['id'],
    ]);

    $normalized = array_map(static function (array $row): array {
        return [
            'id' => $row['id'],
            'name' => $row['contact_name'],
            'phone' => $row['contact_number'],
            'relation' => $row['relation'],
            'priority' => $row['priority'] ?? 'normal',
            'created_at' => $row['created_at'],
        ];
    }, $contacts);

    sendSuccess('Emergency contacts loaded.', [
        'contacts' => $normalized,
        'primary_contact' => $normalized[0] ?? null,
    ]);
} catch (Throwable $e) {
    error_log('Get emergency contacts error: ' . $e->getMessage());
    sendError('Failed to load emergency contacts.', 500);
}
