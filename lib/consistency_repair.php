<?php
declare(strict_types=1);

function vitacityRepairPaymentMethod(?string $method): string
{
    $normalized = strtolower(trim((string) $method));
    return match ($normalized) {
        'card', 'cash', 'wallet', 'netbanking', 'rewards' => $normalized,
        default => 'upi'
    };
}

function vitacityFindLinkedPayment(PDO $db, string $bookingId, string $transactionId = ''): ?array
{
    if (!adminTableExists($db, 'parking_payments')) {
        return null;
    }

    $hasPaymentId = adminColumnExists($db, 'parking_payments', 'payment_id');
    $hasSessionId = adminColumnExists($db, 'parking_payments', 'session_id');
    if (!$hasPaymentId && !$hasSessionId) {
        return null;
    }

    $clauses = [];
    $params = [];

    if ($hasSessionId) {
        $clauses[] = 'session_id = :session_id';
        $params['session_id'] = $bookingId;
    }
    if ($hasPaymentId && $transactionId !== '') {
        $clauses[] = 'payment_id = :payment_id';
        $params['payment_id'] = $transactionId;
    }
    if (!$clauses) {
        return null;
    }

    $selectCols = [];
    if ($hasPaymentId) {
        $selectCols[] = 'payment_id';
    }
    if ($hasSessionId) {
        $selectCols[] = 'session_id';
    }
    if (adminColumnExists($db, 'parking_payments', 'payment_status')) {
        $selectCols[] = 'payment_status';
    }
    if (adminColumnExists($db, 'parking_payments', 'payment_time')) {
        $selectCols[] = 'payment_time';
    }
    $selectList = $selectCols ? implode(', ', $selectCols) : '*';

    return adminFetchOne(
        $db,
        'SELECT ' . $selectList . ' FROM parking_payments WHERE ' . implode(' OR ', $clauses) . ' LIMIT 1',
        $params
    );
}

function vitacityInsertLinkedPayment(PDO $db, array $booking): bool
{
    if (!adminTableExists($db, 'parking_payments')) {
        return false;
    }

    $hasPaymentId = adminColumnExists($db, 'parking_payments', 'payment_id');
    if (!$hasPaymentId) {
        return false;
    }

    $bookingId = trim((string) ($booking['id'] ?? ''));
    if ($bookingId === '') {
        return false;
    }

    $transactionId = trim((string) ($booking['transaction_id'] ?? ''));
    if ($transactionId === '') {
        $transactionId = 'REC-' . strtoupper(substr(str_replace('-', '', $bookingId), 0, 24));
    }

    $hasSessionId = adminColumnExists($db, 'parking_payments', 'session_id');
    $hasAmount = adminColumnExists($db, 'parking_payments', 'amount');
    $hasPaymentMethod = adminColumnExists($db, 'parking_payments', 'payment_method');
    $hasPaymentStatus = adminColumnExists($db, 'parking_payments', 'payment_status');
    $hasPaymentTime = adminColumnExists($db, 'parking_payments', 'payment_time');

    $columns = ['payment_id'];
    $values = [':payment_id'];
    $params = ['payment_id' => $transactionId];
    $updates = [];

    if ($hasSessionId) {
        $columns[] = 'session_id';
        $values[] = ':session_id';
        $params['session_id'] = $bookingId;
        $updates[] = 'session_id = VALUES(session_id)';
    }
    if ($hasAmount) {
        $columns[] = 'amount';
        $values[] = ':amount';
        $params['amount'] = (float) ($booking['total_cost'] ?? 0);
        $updates[] = 'amount = VALUES(amount)';
    }
    if ($hasPaymentMethod) {
        $columns[] = 'payment_method';
        $values[] = ':payment_method';
        $params['payment_method'] = vitacityRepairPaymentMethod((string) ($booking['payment_method'] ?? ''));
        $updates[] = 'payment_method = VALUES(payment_method)';
    }
    if ($hasPaymentStatus) {
        $columns[] = 'payment_status';
        $values[] = "'paid'";
        $updates[] = "payment_status = 'paid'";
    }
    if ($hasPaymentTime) {
        $columns[] = 'payment_time';
        $values[] = ':payment_time';
        $params['payment_time'] = (string) (
            $booking['payment_completed_at']
            ?? $booking['booked_at']
            ?? $booking['created_at']
            ?? date('Y-m-d H:i:s')
        );
        $updates[] = 'payment_time = VALUES(payment_time)';
    }

    adminExec(
        $db,
        sprintf(
            'INSERT INTO parking_payments (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
            implode(', ', $columns),
            implode(', ', $values),
            $updates ? implode(', ', $updates) : 'payment_id = payment_id'
        ),
        $params
    );

    if (trim((string) ($booking['transaction_id'] ?? '')) === '' && adminColumnExists($db, 'bookings', 'transaction_id')) {
        adminExec($db, 'UPDATE bookings SET transaction_id = :transaction_id, updated_at = NOW() WHERE id = :booking_id AND (transaction_id IS NULL OR transaction_id = "")', [
            'transaction_id' => $transactionId,
            'booking_id' => $bookingId,
        ]);
    }

    return true;
}

function vitacityEnsureLiveStateLinked(PDO $db, string $bookingId): bool
{
    if (!adminTableExists($db, 'vitacity_live_state') || !adminColumnExists($db, 'vitacity_live_state', 'booking_id')) {
        return true;
    }

    $existing = adminFetchOne(
        $db,
        'SELECT id FROM vitacity_live_state WHERE booking_id = :booking_id LIMIT 1',
        ['booking_id' => $bookingId]
    );
    if ($existing) {
        return true;
    }

    if (class_exists('ParkingWorkflow') && method_exists('ParkingWorkflow', 'syncLiveStateByBookingId')) {
        ParkingWorkflow::syncLiveStateByBookingId($db, $bookingId);
    }

    $afterSync = adminFetchOne(
        $db,
        'SELECT id FROM vitacity_live_state WHERE booking_id = :booking_id LIMIT 1',
        ['booking_id' => $bookingId]
    );

    return (bool) $afterSync;
}

function vitacityEnsureBookingConsistency(PDO $db, string $bookingId): array
{
    $bookingId = trim($bookingId);
    if ($bookingId === '') {
        return [
            'booking_found' => false,
            'payment_linked' => false,
            'live_state_linked' => false,
            'actions' => [],
        ];
    }

    $paymentCompletedSelect = adminColumnExists($db, 'bookings', 'payment_completed_at')
        ? 'b.payment_completed_at'
        : 'NULL AS payment_completed_at';

    $booking = adminFetchOne(
        $db,
        "
            SELECT
                b.id,
                b.transaction_id,
                b.payment_status,
                b.payment_method,
                b.status,
                b.total_cost,
                b.booked_at,
                b.created_at,
                {$paymentCompletedSelect}
            FROM bookings b
            WHERE b.id = :booking_id
            LIMIT 1
        ",
        ['booking_id' => $bookingId]
    );

    if (!$booking) {
        return [
            'booking_found' => false,
            'payment_linked' => false,
            'live_state_linked' => false,
            'actions' => [],
        ];
    }

    $actions = [];
    $paymentLinked = true;

    $isPaid = strtolower(trim((string) ($booking['payment_status'] ?? ''))) === 'paid';
    if ($isPaid) {
        $transactionId = trim((string) ($booking['transaction_id'] ?? ''));
        $linkedPayment = vitacityFindLinkedPayment($db, $bookingId, $transactionId);

        if (!$linkedPayment) {
            if (vitacityInsertLinkedPayment($db, $booking)) {
                $actions[] = 'payment_row_backfilled';
                $linkedPayment = vitacityFindLinkedPayment($db, $bookingId, trim((string) ($booking['transaction_id'] ?? $transactionId)));
            }
        }

        $paymentLinked = (bool) $linkedPayment;

        if ($paymentLinked && strtolower(trim((string) ($booking['status'] ?? ''))) === 'pending') {
            adminExec(
                $db,
                "UPDATE bookings SET status = 'confirmed', updated_at = NOW() WHERE id = :booking_id AND status = 'pending' AND payment_status = 'paid'",
                ['booking_id' => $bookingId]
            );
            $actions[] = 'status_normalized_to_confirmed';
        }
    }

    $liveStateLinked = vitacityEnsureLiveStateLinked($db, $bookingId);
    if ($liveStateLinked) {
        $actions[] = 'live_state_verified';
    }

    return [
        'booking_found' => true,
        'payment_linked' => $paymentLinked,
        'live_state_linked' => $liveStateLinked,
        'actions' => $actions,
    ];
}

function vitacityRunConsistencyRepair(PDO $db, int $limit = 25, int $throttleSeconds = 60): array
{
    $limit = max(1, min(200, $limit));

    $cacheKey = 'vitacity:consistency_repair:v1';
    if ($throttleSeconds > 0 && function_exists('adminCacheGet') && adminCacheGet($cacheKey) === true) {
        return [
            'skipped' => true,
            'reason' => 'throttled',
            'repaired' => 0,
            'normalized' => 0,
        ];
    }

    if (!adminTableExists($db, 'bookings') || !adminTableExists($db, 'parking_payments')) {
        return [
            'skipped' => true,
            'reason' => 'required_tables_missing',
            'repaired' => 0,
            'normalized' => 0,
        ];
    }

    $hasPaymentId = adminColumnExists($db, 'parking_payments', 'payment_id');
    $hasSessionId = adminColumnExists($db, 'parking_payments', 'session_id');
    if (!$hasPaymentId && !$hasSessionId) {
        return [
            'skipped' => true,
            'reason' => 'payment_link_columns_missing',
            'repaired' => 0,
            'normalized' => 0,
        ];
    }

    $joinParts = [];
    if ($hasSessionId) {
        $joinParts[] = 'p.session_id = b.id';
    }
    if ($hasPaymentId) {
        $joinParts[] = "(b.transaction_id IS NOT NULL AND b.transaction_id <> '' AND p.payment_id = b.transaction_id)";
    }
    $joinSql = implode(' OR ', $joinParts);
    $nullCheck = $hasPaymentId ? 'p.payment_id IS NULL' : 'p.session_id IS NULL';
    $orderExpr = adminColumnExists($db, 'bookings', 'payment_completed_at')
        ? 'COALESCE(b.payment_completed_at, b.booked_at, b.created_at)'
        : 'COALESCE(b.booked_at, b.created_at)';

    $candidates = adminFetchAll(
        $db,
        "
            SELECT b.id
            FROM bookings b
            LEFT JOIN parking_payments p ON {$joinSql}
            WHERE b.payment_status = 'paid' AND {$nullCheck}
            ORDER BY {$orderExpr} DESC
            LIMIT {$limit}
        "
    );

    $repaired = 0;
    foreach ($candidates as $candidate) {
        $bookingId = trim((string) ($candidate['id'] ?? ''));
        if ($bookingId === '') {
            continue;
        }
        $result = vitacityEnsureBookingConsistency($db, $bookingId);
        if (in_array('payment_row_backfilled', $result['actions'] ?? [], true)) {
            $repaired++;
        }
    }

    $normalizedStmt = adminExec(
        $db,
        "
            UPDATE bookings b
            SET b.status = 'confirmed', b.updated_at = NOW()
            WHERE b.payment_status = 'paid'
              AND b.status = 'pending'
              AND EXISTS (
                    SELECT 1
                    FROM parking_payments p
                    WHERE {$joinSql}
              )
        "
    );

    $normalized = (int) $normalizedStmt->rowCount();

    if ($throttleSeconds > 0 && function_exists('adminCacheSet')) {
        adminCacheSet($cacheKey, true, $throttleSeconds);
    }

    return [
        'skipped' => false,
        'repaired' => $repaired,
        'normalized' => $normalized,
    ];
}


