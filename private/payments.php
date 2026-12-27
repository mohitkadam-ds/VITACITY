<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'payments';

$from = trim((string) ($_GET['from'] ?? date('Y-m-01')));
$to = trim((string) ($_GET['to'] ?? date('Y-m-d')));

$payments = adminFetchAll($db, "
    SELECT b.booking_code, b.total_cost, b.payment_method, b.payment_status,
           COALESCE(b.payment_completed_at, b.booked_at, b.created_at) AS paid_at,
           u.full_name, z.name AS zone_name
    FROM bookings b
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN zones z ON b.zone_id = z.id
    WHERE DATE(COALESCE(b.payment_completed_at, b.booked_at, b.created_at)) BETWEEN :from AND :to
    ORDER BY paid_at DESC
", ['from' => $from, 'to' => $to]);

$revenue = adminFetchOne($db, "
    SELECT COALESCE(SUM(total_cost),0) AS total
    FROM bookings
    WHERE payment_status = 'paid'
      AND DATE(COALESCE(payment_completed_at, booked_at, created_at)) BETWEEN :from AND :to
", ['from' => $from, 'to' => $to]);

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Financial Operations</div>
        <h1>Payments</h1>
        <p>Track transaction throughput, filter by date, and export audit-ready payment reports in CSV or PDF.</p>
    </div>
    <div class="page-actions">
        <a class="ghost export-button" href="/VITACITY/api/admin/export.php?type=payments&from=<?php echo urlencode($from); ?>&to=<?php echo urlencode($to); ?>"><i class="fa-solid fa-file-export"></i> Export CSV</a>
        <a class="ghost export-button" href="/VITACITY/api/admin/export.php?type=payments&format=pdf&from=<?php echo urlencode($from); ?>&to=<?php echo urlencode($to); ?>"><i class="fa-solid fa-file-pdf"></i> Export PDF</a>
    </div>
</div>

<div class="card">
    <form method="GET" class="form-grid">
        <div><label>From</label><input type="date" name="from" value="<?php echo htmlspecialchars($from, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div><label>To</label><input type="date" name="to" value="<?php echo htmlspecialchars($to, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div><label>Total revenue</label><div class="stat-value"><?php echo 'Rs ' . number_format((float) ($revenue['total'] ?? 0), 2); ?></div></div>
        <div style="align-self:end;"><button class="primary" type="submit">Apply Filter</button></div>
    </form>
</div>

<div class="table-card">
    <div class="table-header">
        <div><h3>Transactions</h3><small class="stat-label">Filtered payment activity</small></div>
        <input type="text" placeholder="Search payments" data-table-search="paymentTable">
    </div>
    <div class="table-wrap">
        <table data-table id="paymentTable" data-page-size="12">
            <thead><tr><th>Booking</th><th>User</th><th>Zone</th><th>Method</th><th>Status</th><th>Amount</th><th>Paid At</th></tr></thead>
            <tbody>
            <?php foreach ($payments as $payment): ?>
                <tr>
                    <td><?php echo htmlspecialchars($payment['booking_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($payment['full_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($payment['zone_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($payment['payment_method'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><span class="badge-pill <?php echo ($payment['payment_status'] ?? '') === 'paid' ? 'success' : 'danger'; ?>"><?php echo htmlspecialchars($payment['payment_status'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td><?php echo 'Rs ' . number_format((float) ($payment['total_cost'] ?? 0), 2); ?></td>
                    <td><?php echo htmlspecialchars($payment['paid_at'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="paymentTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
