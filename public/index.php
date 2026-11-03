<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
$pdo = getDB();
$user = currentUser();
$pageTitle = 'Overview';
require __DIR__ . '/../includes/header.php';

$permissions = require __DIR__ . '/../config/permissions.php';
$allowed = $user['role'] === 'admin'
    ? ['patients','appointments','staff','payroll','financial','inventory','referral','reports','audit']
    : ($permissions[$user['role']] ?? []);

$stats = [];
if (in_array('patients', $allowed, true)) {
    $stats[] = ['label'=>'Registered Patients','value'=>$pdo->query("SELECT COUNT(*) c FROM patients WHERE archived_at IS NULL")->fetch()['c'],'hint'=>'Active patient records','icon'=>'♧'];
}
if (in_array('appointments', $allowed, true)) {
    $stats[] = ['label'=>"Today's Queue",'value'=>$pdo->query("SELECT COUNT(*) c FROM appointments WHERE scheduled_date = CURDATE() AND status IN ('waiting','in-consultation')")->fetch()['c'],'hint'=>'Waiting or in consultation','icon'=>'▦'];
}
if (in_array('inventory', $allowed, true)) {
    $stats[] = ['label'=>'Low Stock Items','value'=>$pdo->query("SELECT COUNT(*) c FROM inventory_items WHERE quantity_on_hand <= reorder_level")->fetch()['c'],'hint'=>'Items needing attention','icon'=>'✚'];
}
if (in_array('referral', $allowed, true)) {
    $stats[] = ['label'=>'Pending Referrals','value'=>$pdo->query("SELECT COUNT(*) c FROM referrals WHERE status = 'pending'")->fetch()['c'],'hint'=>'Awaiting next action','icon'=>'⇢'];
}
if (in_array('staff', $allowed, true)) {
    $stats[] = ['label'=>'Active Staff','value'=>$pdo->query("SELECT COUNT(*) c FROM staff WHERE status='active'")->fetch()['c'],'hint'=>'Active team members','icon'=>'♙'];
}
if (in_array('payroll', $allowed, true)) {
    $stats[] = ['label'=>'Draft Payrolls','value'=>$pdo->query("SELECT COUNT(*) c FROM payroll WHERE status='draft'")->fetch()['c'],'hint'=>'Awaiting review','icon'=>'₱'];
}
if (in_array('financial', $allowed, true)) {
    $bal = $pdo->query("SELECT COALESCE(SUM(CASE WHEN txn_type='income' THEN amount ELSE -amount END),0) b FROM financial_transactions")->fetch()['b'];
    $stats[] = ['label'=>'Fund Balance','value'=>'₱'.number_format((float)$bal,2),'hint'=>'Recorded available balance','icon'=>'◫'];
}
$quickLinks = [
    'patients'=>['label'=>'Register a patient','url'=>'/modules/patients/index.php','icon'=>'+','desc'=>'Create a new patient record'],
    'appointments'=>['label'=>'Manage today’s queue','url'=>'/modules/appointments/index.php','icon'=>'▦','desc'=>'View appointments and walk-ins'],
    'inventory'=>['label'=>'Check inventory','url'=>'/modules/inventory/index.php','icon'=>'✚','desc'=>'Review medicine and supply levels'],
    'referral'=>['label'=>'Create a referral','url'=>'/modules/referral/index.php','icon'=>'⇢','desc'=>'Coordinate a patient referral'],
    'reports'=>['label'=>'View reports','url'=>'/modules/reports/index.php','icon'=>'▥','desc'=>'Review service activity'],
];
?>
<section class="welcome-panel">
    <div class="welcome-copy">
        <span class="eyebrow">BARANGAY HEALTH CENTER WORKSPACE</span>
        <h1>Good day, <?= htmlspecialchars($user['full_name']) ?> <span class="wave">✦</span></h1>
        <p>Your community health workspace is ready. Here’s an overview of the activity available to your role.</p>
        <div class="welcome-meta"><span class="live-dot"></span> Secure session <span class="meta-divider">·</span><?= htmlspecialchars(ucfirst($user['role'])) ?> access</div>
    </div>
    <div class="welcome-art" aria-hidden="true"><div class="art-ring ring-one"></div><div class="art-ring ring-two"></div><div class="art-cross">+</div><div class="art-orbit">✚</div></div>
</section>

<div class="section-heading"><div><span class="eyebrow">AT A GLANCE</span><h2>Center overview</h2><p>Key figures based on your authorized modules.</p></div><span class="date-chip"><?= htmlspecialchars(date('l, F j, Y')) ?></span></div>

<?php if ($stats): ?>
<div class="grid dashboard-stats">
    <?php foreach ($stats as $i=>$stat): ?>
    <article class="stat dashboard-stat stat-tone-<?= $i % 4 ?>">
        <div class="stat-top"><span class="stat-icon"><?= htmlspecialchars($stat['icon']) ?></span><span class="stat-kicker">CURRENT</span></div>
        <h3><?= htmlspecialchars((string)$stat['value']) ?></h3>
        <p><?= htmlspecialchars($stat['label']) ?></p>
        <small><?= htmlspecialchars($stat['hint']) ?></small>
    </article>
    <?php endforeach; ?>
</div>
<?php else: ?>
<div class="card"><p>Your account does not currently have dashboard modules assigned. Contact your system administrator if you believe this is incorrect.</p></div>
<?php endif; ?>

<div class="section-heading quick-heading"><div><span class="eyebrow">SHORTCUTS</span><h2>Quick access</h2><p>Jump directly to the tasks you use most.</p></div></div>
<div class="quick-grid">
<?php foreach ($quickLinks as $key=>$link): if (!in_array($key, $allowed, true)) continue; ?>
<a class="quick-card" href="<?= htmlspecialchars($link['url']) ?>"><span class="quick-icon"><?= htmlspecialchars($link['icon']) ?></span><span class="quick-text"><strong><?= htmlspecialchars($link['label']) ?></strong><small><?= htmlspecialchars($link['desc']) ?></small></span><span class="quick-arrow">↗</span></a>
<?php endforeach; ?>
</div>
<div class="dashboard-note"><span class="note-icon">✓</span><span><strong>Privacy reminder</strong><small>Use BHIMS only for authorized care and administrative work. Keep patient information private and sign out when your shift ends.</small></span></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
