<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

if (!headers_sent()) {
    header('Content-Type: text/plain; charset=UTF-8');
}

$allowedStatuses = ['GREEN', 'YELLOW', 'ORANGE', 'RED'];
$status = 'GREEN';

try {
    global $db;

    if (isset($db) && $db instanceof PDO) {
        $stmt = $db->query('SELECT led_status FROM vitacity_live_state LIMIT 1');
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        if (is_array($row) && array_key_exists('led_status', $row)) {
            $candidate = strtoupper(trim((string) $row['led_status']));
            if ($candidate !== '' && in_array($candidate, $allowedStatuses, true)) {
                $status = $candidate;
            }
        }
    } else {
        error_log('[GET_SLOT_STATUS] Shared DB handle is unavailable.');
    }
} catch (Throwable $e) {
    error_log('[GET_SLOT_STATUS] ' . $e->getMessage());
    $status = 'GREEN';
}

echo $status;
exit;

