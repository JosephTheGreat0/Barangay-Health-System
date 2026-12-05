<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
requireRole(['admin']);

$pdo = getDB();
$pageTitle = 'AI Peak-Hour Analytics';
$timezone = new DateTimeZone('Asia/Manila');
$today = new DateTimeImmutable('today', $timezone);
$windowStart = $today->modify('-179 days')->format('Y-m-d');
$firstArrival = $pdo->query("SELECT MIN(DATE(arrived_at)) FROM appointments WHERE arrived_at IS NOT NULL")->fetchColumn();
$startDate = ($firstArrival && $firstArrival > $windowStart) ? $firstArrival : $windowStart;

// Only confirmed arrival timestamps are included. Scheduled times are not treated as arrivals.
$hourly = $pdo->query("SELECT HOUR(arrived_at) AS hour_no, COUNT(*) AS total FROM appointments WHERE arrived_at IS NOT NULL AND arrived_at >= DATE_SUB(CURDATE(), INTERVAL 180 DAY) GROUP BY HOUR(arrived_at) ORDER BY hour_no")->fetchAll();
$weekday = $pdo->query("SELECT DAYOFWEEK(arrived_at) AS weekday_no, DAYNAME(arrived_at) AS weekday_name, COUNT(*) AS total FROM appointments WHERE arrived_at IS NOT NULL AND arrived_at >= DATE_SUB(CURDATE(), INTERVAL 180 DAY) GROUP BY DAYOFWEEK(arrived_at), DAYNAME(arrived_at) ORDER BY weekday_no")->fetchAll();
$monthly = $pdo->query("SELECT DATE_FORMAT(arrived_at, '%Y-%m') AS month_key, DATE_FORMAT(arrived_at, '%b %Y') AS month_label, COUNT(*) AS total FROM appointments WHERE arrived_at IS NOT NULL GROUP BY DATE_FORMAT(arrived_at, '%Y-%m'), DATE_FORMAT(arrived_at, '%b %Y') ORDER BY month_key DESC LIMIT 12")->fetchAll();
$dailyRows = $pdo->query("SELECT DATE(arrived_at) AS visit_day, COUNT(*) AS total FROM appointments WHERE arrived_at IS NOT NULL AND arrived_at >= DATE_SUB(CURDATE(), INTERVAL 179 DAY) GROUP BY DATE(arrived_at) ORDER BY visit_day")->fetchAll();
$totalArrivals = (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE arrived_at IS NOT NULL")->fetchColumn();

$hourMap = array_fill(0, 24, 0);
foreach ($hourly as $row) { $hourMap[(int)$row['hour_no']] = (int)$row['total']; }
$weekdayMap = [];
foreach ($weekday as $row) { $weekdayMap[$row['weekday_name']] = (int)$row['total']; }
$peakHour = max($hourMap);
$peakHourIndex = $peakHour > 0 ? array_search($peakHour, $hourMap, true) : null;
$peakWeekday = null;
if ($weekday) {
    usort($weekday, static fn($a, $b) => (int)$b['total'] <=> (int)$a['total']);
    $peakWeekday = $weekday[0];
}
$peakMonth = $monthly[0] ?? null;
if ($monthly) {
    $maxMonth = $monthly;
    usort($maxMonth, static fn($a, $b) => (int)$b['total'] <=> (int)$a['total']);
    $peakMonth = $maxMonth[0];
}

// Build a continuous daily series (zero-arrival days matter to the forecasting model).
$dailyMap = [];
foreach ($dailyRows as $row) { $dailyMap[$row['visit_day']] = (int)$row['total']; }
$history = [];
$cursor = new DateTimeImmutable($startDate, $timezone);
for ($i = 0; $i < 180; $i++) {
    $key = $cursor->format('Y-m-d');
    $history[] = ['date' => $key, 'count' => $dailyMap[$key] ?? 0];
    $cursor = $cursor->modify('+1 day');
}

$forecast = null;
$forecastError = '';
if (function_exists('curl_init') && count($history) >= 28 && array_sum(array_column($history, 'count')) >= 30) {
    $ch = curl_init(AI_SERVICE_URL . '/predict');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['history' => $history, 'days' => 7], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 20,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response !== false && $httpCode === 200) {
        $decoded = json_decode($response, true);
        if (is_array($decoded) && isset($decoded['forecast'])) { $forecast = $decoded; }
        else { $forecastError = 'The forecasting service returned an unreadable response.'; }
    } else {
        $forecastError = $httpCode === 422 ? 'More historical arrival data is needed to train the model.' : 'The local AI service is not available. Check that the bhims_ai container is running.';
        if ($curlError !== '') { error_log('BHIMS AI service connection: ' . $curlError); }
    }
} else {
    $forecastError = 'Forecasting becomes available after at least 28 calendar days and 30 recorded arrivals.';
}

logAction('VIEW', 'analytics', null, 'Viewed peak-hour and traffic analytics.');
function analyticsTimeLabel(int $hour): string {
    return date('g A', mktime($hour, 0, 0));
}
function analyticsBarWidth(int $value, int $max): int {
    return $max > 0 ? max(2, (int)round(($value / $max) * 100)) : 0;
}
$maxHour = max($hourMap);
$maxWeekday = $weekday ? max(array_map(static fn($r) => (int)$r['total'], $weekday)) : 0;
$monthRows = $monthly;
require __DIR__ . '/../../../includes/header.php';
?>
<div class="section-heading">
  <div><span class="eyebrow">ADMINISTRATION · DATA INTELLIGENCE</span><h2>AI Peak-Hour Analytics</h2><p>Understand when clients arrive and prepare the health center for busy periods.</p></div>
  <span class="date-chip">Last 180 days · <?= date('M j, Y') ?></span>
</div>
<div class="dashboard-stats">
  <div class="card dashboard-stat"><div class="stat-top"><span class="stat-kicker">RECORDED ARRIVALS</span><span class="stat-icon">♙</span></div><h3><?= number_format($totalArrivals) ?></h3><small>All time, based on actual check-ins</small></div>
  <div class="card dashboard-stat"><div class="stat-top"><span class="stat-kicker">BUSIEST HOUR</span><span class="stat-icon">◷</span></div><h3><?= $peakHourIndex !== null ? htmlspecialchars(analyticsTimeLabel((int)$peakHourIndex)) : 'Not available' ?></h3><small><?= $peakHour ? number_format($peakHour) . ' arrivals in the last 180 days' : 'No arrival records yet' ?></small></div>
  <div class="card dashboard-stat"><div class="stat-top"><span class="stat-kicker">BUSIEST WEEKDAY</span><span class="stat-icon">▦</span></div><h3><?= $peakWeekday ? htmlspecialchars($peakWeekday['weekday_name']) : 'Not available' ?></h3><small><?= $peakWeekday ? number_format((int)$peakWeekday['total']) . ' recorded arrivals' : 'No arrival records yet' ?></small></div>
  <div class="card dashboard-stat"><div class="stat-top"><span class="stat-kicker">BUSIEST MONTH</span><span class="stat-icon">▤</span></div><h3><?= $peakMonth ? htmlspecialchars($peakMonth['month_label']) : 'Not available' ?></h3><small><?= $peakMonth ? number_format((int)$peakMonth['total']) . ' recorded arrivals' : 'No arrival records yet' ?></small></div>
</div>
<div class="analytics-grid">
  <section class="card analytics-panel">
    <div class="section-heading"><div><h3>Client arrivals by hour</h3><p>Actual check-in time · last 180 days</p></div></div>
    <?php foreach ($hourMap as $hour => $count): ?>
      <div class="analytics-bar-row"><span><?= htmlspecialchars(analyticsTimeLabel($hour)) ?></span><div class="analytics-track"><i style="width:<?= analyticsBarWidth($count, $maxHour) ?>%"></i></div><b><?= number_format($count) ?></b></div>
    <?php endforeach; ?>
  </section>
  <section class="card analytics-panel">
    <div class="section-heading"><div><h3>Arrivals by weekday</h3><p>Which days receive the most clients?</p></div></div>
    <?php
    $weekdayOrder = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
    foreach ($weekdayOrder as $day): $count = $weekdayMap[$day] ?? 0; ?>
      <div class="analytics-bar-row"><span><?= $day ?></span><div class="analytics-track"><i style="width:<?= analyticsBarWidth($count, $maxWeekday) ?>%"></i></div><b><?= number_format($count) ?></b></div>
    <?php endforeach; ?>
  </section>
</div>
<section class="card analytics-panel" style="margin-top:18px">
  <div class="section-heading"><div><h3>Monthly client traffic</h3><p>Actual arrival counts grouped by calendar month</p></div></div>
  <?php if (!$monthRows): ?><p>No recorded arrivals yet. Check in clients through Appointments &amp; Queue to start collecting data.</p><?php else: ?>
  <div class="table-wrap"><table><thead><tr><th>Month</th><th>Recorded arrivals</th></tr></thead><tbody>
  <?php foreach ($monthRows as $month): ?><tr><td><?= htmlspecialchars($month['month_label']) ?></td><td><?= number_format((int)$month['total']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</section>
<section class="card analytics-panel" style="margin-top:18px">
  <div class="section-heading"><div><span class="eyebrow">LOCAL MACHINE LEARNING</span><h3>Next 7 days — AI traffic forecast</h3><p>Random Forest regression trained on daily arrival history.</p></div><span class="badge badge-ok">No paid AI API</span></div>
  <?php if ($forecast): ?>
    <div class="forecast-grid">
      <?php foreach ($forecast['forecast'] as $item): ?>
        <div class="forecast-day"><small><?= htmlspecialchars(date('D, M j', strtotime($item['date']))) ?></small><strong><?= number_format((int)$item['predicted_clients']) ?></strong><span>estimated clients</span></div>
      <?php endforeach; ?>
    </div>
    <p class="muted">Model: <?= htmlspecialchars($forecast['model']) ?> · Training days: <?= (int)$forecast['training_days'] ?> · Training samples: <?= (int)$forecast['training_samples'] ?></p>
    <div class="dashboard-note"><span class="note-icon">i</span><span><strong>Forecast limitation</strong><small><?= htmlspecialchars($forecast['notice']) ?></small></span></div>
  <?php else: ?>
    <div class="dashboard-note"><span class="note-icon">i</span><span><strong>Forecast not ready</strong><small><?= htmlspecialchars($forecastError) ?> The historical peak-hour, weekday, and monthly statistics above remain available.</small></span></div>
  <?php endif; ?>
</section>
<div class="dashboard-note"><span class="note-icon">✓</span><span><strong>Privacy and data use</strong><small>The forecasting service receives daily arrival totals only. It does not receive patient names, diagnoses, contact details, or other personal health information.</small></span></div>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
