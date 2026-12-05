<?php
declare(strict_types=1);

// BHIMS Overview / Dashboard.
// Displays data analytics across all modules. The staff account creation
// functionality has been moved to the dedicated "Created Accounts" module
// (public/modules/created_account/index.php).


require_once dirname(__DIR__) . '/includes/auth.php';
requireRole(['admin']);

$pdo = getDB();
$user = currentUser();
$pageTitle = 'Overview';
$message = '';
$error = '';

function overviewEscape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// Helper: run a COUNT query safely and return an integer.
function countScalar(PDO $pdo, string $sql, array $params = []): int {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log('BHIMS overview analytics error: ' . $e->getMessage());
        return 0;
    }
}

// --- Patients module analytics ---
$patientsTotal = countScalar($pdo, "SELECT COUNT(*) FROM patients WHERE archived_at IS NULL");

// --- Appointments module analytics ---
$appointmentsTotal = countScalar($pdo, "SELECT COUNT(*) FROM appointments");
$appointmentsToday = countScalar($pdo, "SELECT COUNT(*) FROM appointments WHERE DATE(created_at) = CURDATE()");
$appointmentsWaiting = countScalar($pdo, "SELECT COUNT(*) FROM appointments WHERE status = 'waiting'");
$appointmentsCompleted = countScalar($pdo, "SELECT COUNT(*) FROM appointments WHERE status = 'completed'");

// --- Staff module analytics ---
$staffActive = countScalar($pdo, "SELECT COUNT(*) FROM staff WHERE status = 'active'");
$staffTotal = countScalar($pdo, "SELECT COUNT(*) FROM staff");

// --- Payroll module analytics ---
$payrollTotal = countScalar($pdo, "SELECT COUNT(*) FROM payroll");
$payrollNet = (float)countScalar($pdo, "SELECT COALESCE(SUM(net_pay),0) FROM payroll WHERE status IN ('approved','paid')");

// --- Financial module analytics ---
$financialIncome = (float)countScalar($pdo, "SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE txn_type = 'income'");
$financialExpense = (float)countScalar($pdo, "SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE txn_type = 'expense'");
$financialNet = $financialIncome - $financialExpense;

// --- Inventory module analytics ---
$inventoryItems = countScalar($pdo, "SELECT COUNT(*) FROM inventory_items");
$inventoryLowStock = countScalar($pdo, "SELECT COUNT(*) FROM inventory_items WHERE quantity_on_hand > 0 AND quantity_on_hand < reorder_level");
$inventoryOutOfStock = countScalar($pdo, "SELECT COUNT(*) FROM inventory_items WHERE quantity_on_hand = 0");

// --- Referral module analytics ---
$referralsTotal = countScalar($pdo, "SELECT COUNT(*) FROM referrals");
$referralsPending = countScalar($pdo, "SELECT COUNT(*) FROM referrals WHERE status = 'pending'");

// --- Users module analytics ---
$usersTotal = countScalar($pdo, "SELECT COUNT(*) FROM users");
$usersActive = countScalar($pdo, "SELECT COUNT(*) FROM users WHERE status = 'active'");

// --- Audit module analytics ---
$auditRecent = countScalar($pdo, "SELECT COUNT(*) FROM audit_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
$auditTotal = countScalar($pdo, "SELECT COUNT(*) FROM audit_log");

// --- Recent audit activity (last 10 entries) ---
$recentAudit = [];
try {
    $rows = $pdo->query(
        'SELECT username, action, module, created_at
         FROM audit_log
         ORDER BY created_at DESC
         LIMIT 10'
    )->fetchAll();
    foreach ($rows as $row) {
        $recentAudit[] = [
            'username' => overviewEscape((string)($row['username'] ?? 'system')),
            'action'   => overviewEscape((string)($row['action'] ?? '')),
            'module'   => overviewEscape((string)($row['module'] ?? '')),
            'created_at' => overviewEscape((string)($row['created_at'] ?? '')),
        ];
    }
} catch (PDOException $e) {
    error_log('BHIMS overview recent audit error: ' . $e->getMessage());
}


// --- Dashboard chart data: actual records from the existing database ---
$chartMonths = [];
$monthCursor = new DateTimeImmutable('first day of this month');
for ($i = 5; $i >= 0; $i--) {
    $month = $monthCursor->modify("-{$i} months");
    $key = $month->format('Y-m');
    $chartMonths[$key] = [
        'label' => $month->format('M'),
        'visits' => 0,
        'appointments' => 0,
    ];
}
try {
    $visitStmt = $pdo->query(
        "SELECT DATE_FORMAT(arrived_at, '%Y-%m') AS month_key, COUNT(*) AS total
         FROM appointments
         WHERE arrived_at IS NOT NULL
           AND arrived_at >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
           AND arrived_at < DATE_ADD(LAST_DAY(CURDATE()), INTERVAL 1 DAY)
         GROUP BY DATE_FORMAT(arrived_at, '%Y-%m')"
    );
    foreach ($visitStmt->fetchAll() as $row) {
        if (isset($chartMonths[$row['month_key']])) {
            $chartMonths[$row['month_key']]['visits'] = (int)$row['total'];
        }
    }

    $appointmentStmt = $pdo->query(
        "SELECT DATE_FORMAT(scheduled_date, '%Y-%m') AS month_key, COUNT(*) AS total
         FROM appointments
         WHERE scheduled_date >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 5 MONTH), '%Y-%m-01')
           AND scheduled_date < DATE_ADD(LAST_DAY(CURDATE()), INTERVAL 1 DAY)
         GROUP BY DATE_FORMAT(scheduled_date, '%Y-%m')"
    );
    foreach ($appointmentStmt->fetchAll() as $row) {
        if (isset($chartMonths[$row['month_key']])) {
            $chartMonths[$row['month_key']]['appointments'] = (int)$row['total'];
        }
    }
} catch (PDOException $e) {
    error_log('BHIMS overview chart query error: ' . $e->getMessage());
}

$inventoryAvailable = countScalar($pdo, "SELECT COUNT(*) FROM inventory_items WHERE quantity_on_hand >= reorder_level AND quantity_on_hand > 0");
$inventoryStatusTotal = $inventoryAvailable + $inventoryLowStock + $inventoryOutOfStock;
$peakHourCount = 0;
$peakHourLabel = 'Not available';
try {
    $peakHourRow = $pdo->query(
        "SELECT HOUR(arrived_at) AS hour_no, COUNT(*) AS total
         FROM appointments
         WHERE arrived_at IS NOT NULL
           AND arrived_at >= DATE_SUB(NOW(), INTERVAL 180 DAY)
         GROUP BY HOUR(arrived_at)
         ORDER BY total DESC
         LIMIT 1"
    )->fetch();
    if ($peakHourRow) {
        $peakHourCount = (int)$peakHourRow['total'];
        $peakHourLabel = date('g A', mktime((int)$peakHourRow['hour_no'], 0, 0));
    }
} catch (PDOException $e) {
    error_log('BHIMS overview peak-hour query error: ' . $e->getMessage());
}

$maxVisit = max(1, ...array_column($chartMonths, 'visits'));
$maxAppointments = max(1, ...array_column($chartMonths, 'appointments'));
$visitTotalSixMonths = array_sum(array_column($chartMonths, 'visits'));
$appointmentTotalSixMonths = array_sum(array_column($chartMonths, 'appointments'));

logAction('VIEW', 'overview', null, 'Viewed system overview analytics dashboard.');

require dirname(__DIR__) . '/includes/header.php';
?>
<div class="section-heading">
    <div>
        <span class="eyebrow">OVERVIEW · DATA ANALYTICS</span>
        <h2>System Overview</h2>
        <p>Key metrics across all BHIMS modules. Staff account creation is now handled in the dedicated Created Accounts module.</p>
    </div>
</div>

<?php if ($message): ?><div class="success" role="status"><?= overviewEscape($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="error" role="alert"><?= overviewEscape($error) ?></div><?php endif; ?>

<div class="dashboard-stats">
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">PATIENTS</span><span class="stat-icon">♧</span></div>
        <h3><?= number_format($patientsTotal) ?></h3>
        <small>Active patient records</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">APPOINTMENTS</span><span class="stat-icon">▦</span></div>
        <h3><?= number_format($appointmentsTotal) ?></h3>
        <small><?= number_format($appointmentsToday) ?> today · <?= number_format($appointmentsWaiting) ?> waiting</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">STAFF</span><span class="stat-icon">♙</span></div>
        <h3><?= number_format($staffActive) ?></h3>
        <small><?= number_format($staffTotal) ?> total · active / on record</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">USERS</span><span class="stat-icon">◐</span></div>
        <h3><?= number_format($usersTotal) ?></h3>
        <small><?= number_format($usersActive) ?> active accounts</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">PAYROLL</span><span class="stat-icon">₱</span></div>
        <h3><?= number_format($payrollNet, 2) ?></h3>
        <small>Net pay (approved/paid) · <?= number_format($payrollTotal) ?> records</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">FINANCIAL</span><span class="stat-icon">◫</span></div>
        <h3><?= number_format($financialNet, 2) ?></h3>
        <small>₱<?= number_format($financialIncome, 2) ?> income · ₱<?= number_format($financialExpense, 2) ?> expense</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">INVENTORY</span><span class="stat-icon">✚</span></div>
        <h3><?= number_format($inventoryItems) ?></h3>
        <small><?= number_format($inventoryLowStock) ?> low stock · <?= number_format($inventoryOutOfStock) ?> out of stock</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">REFERRALS</span><span class="stat-icon">⇢</span></div>
        <h3><?= number_format($referralsTotal) ?></h3>
        <small><?= number_format($referralsPending) ?> pending</small>
    </div>
    <div class="card dashboard-stat">
        <div class="stat-top"><span class="stat-kicker">AUDIT TRAIL</span><span class="stat-icon">◷</span></div>
        <h3><?= number_format($auditRecent) ?></h3>
        <small>Events in the last 7 days · <?= number_format($auditTotal) ?> total</small>
    </div>
</div>


<section class="overview-chart-grid" aria-label="System analytics charts">
    <div class="card overview-chart-card">
        <div class="section-heading">
            <div><span class="eyebrow">PATIENT ACTIVITY</span><h3>Monthly patient visits</h3><p>Confirmed arrivals · last 6 months</p></div>
            <strong class="overview-chart-total"><?= number_format($visitTotalSixMonths) ?><small> visits</small></strong>
        </div>
        <div class="overview-bars" role="img" aria-label="Monthly patient visits bar chart">
            <?php foreach ($chartMonths as $month): ?>
                <div class="overview-bar-column">
                    <strong><?= number_format($month['visits']) ?></strong>
                    <div class="overview-bar-track"><i style="height:<?= (int)round(($month['visits'] / $maxVisit) * 100) ?>%"></i></div>
                    <span><?= overviewEscape($month['label']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card overview-chart-card">
        <div class="section-heading">
            <div><span class="eyebrow">SCHEDULING</span><h3>Appointment trends</h3><p>Appointments by scheduled month · last 6 months</p></div>
            <strong class="overview-chart-total"><?= number_format($appointmentTotalSixMonths) ?><small> appointments</small></strong>
        </div>
        <div class="overview-bars overview-bars-alt" role="img" aria-label="Monthly appointment totals bar chart">
            <?php foreach ($chartMonths as $month): ?>
                <div class="overview-bar-column">
                    <strong><?= number_format($month['appointments']) ?></strong>
                    <div class="overview-bar-track"><i style="height:<?= (int)round(($month['appointments'] / $maxAppointments) * 100) ?>%"></i></div>
                    <span><?= overviewEscape($month['label']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card overview-chart-card overview-inventory-card">
        <div class="section-heading">
            <div><span class="eyebrow">STOCK MONITORING</span><h3>Inventory status</h3><p>Current item quantities compared with reorder levels</p></div>
        </div>
        <?php if ($inventoryStatusTotal > 0): ?>
            <?php $availablePct = ($inventoryAvailable / $inventoryStatusTotal) * 100; $lowPct = ($inventoryLowStock / $inventoryStatusTotal) * 100; ?>
            <div class="overview-inventory-meter" role="img" aria-label="Inventory: <?= $inventoryAvailable ?> available, <?= $inventoryLowStock ?> low stock, <?= $inventoryOutOfStock ?> out of stock">
                <span style="width:<?= $availablePct ?>%"></span><span style="width:<?= $lowPct ?>%"></span><span style="width:<?= 100 - $availablePct - $lowPct ?>%"></span>
            </div>
            <div class="overview-legend">
                <div><i class="legend-available"></i><span>Available</span><b><?= number_format($inventoryAvailable) ?></b></div>
                <div><i class="legend-low"></i><span>Low stock</span><b><?= number_format($inventoryLowStock) ?></b></div>
                <div><i class="legend-out"></i><span>Out of stock</span><b><?= number_format($inventoryOutOfStock) ?></b></div>
            </div>
        <?php else: ?>
            <p class="overview-empty">No inventory items have been recorded yet.</p>
        <?php endif; ?>
        <a class="overview-chart-link" href="/modules/inventory/index.php">Open inventory module →</a>
    </div>

    <div class="card overview-chart-card overview-peak-card">
        <div class="section-heading">
            <div><span class="eyebrow">ARRIVAL INTELLIGENCE</span><h3>Peak-hour snapshot</h3><p>Based on actual check-in timestamps · last 180 days</p></div>
        </div>
        <div class="overview-peak-value"><?= overviewEscape($peakHourLabel) ?></div>
        <p class="overview-peak-caption"><?= $peakHourCount > 0 ? number_format($peakHourCount) . ' arrivals recorded during this hour' : 'No confirmed arrival times recorded yet' ?></p>
        <a class="overview-chart-link" href="/modules/analytics/index.php">Open AI Peak-Hour Analytics →</a>
    </div>
</section>

<div class="card" style="margin-top:24px">
    <div class="section-heading" style="margin-bottom:12px">
        <div><span class="eyebrow">RECENT ACTIVITY</span><h3>Recent audit trail entries</h3><p>Latest logged actions across the system.</p></div>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Module</th></tr></thead>
            <tbody>
            <?php if ($recentAudit): ?>
                <?php foreach ($recentAudit as $entry): ?>
                    <tr>
                        <td><?= overviewEscape($entry['created_at']) ?></td>
                        <td><?= overviewEscape($entry['username']) ?></td>
                        <td><?= overviewEscape($entry['action']) ?></td>
                        <td><?= overviewEscape($entry['module']) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="4">No recent audit activity.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="dashboard-note">
    <span class="note-icon">i</span>
    <span><strong>How to read this dashboard</strong><small>Figures are live counts from each module's table. Patient counts exclude archived records. Financial figures are the sum of recorded income and expense transactions. Use the Created Accounts module to manage staff logins and the Analytics module for AI peak-hour forecasting.</small></span>
</div>
<?php require dirname(__DIR__) . '/includes/footer.php'; ?>
