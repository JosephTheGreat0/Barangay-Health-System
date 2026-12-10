<?php
require_once __DIR__ . '/auth.php';
$user = currentUser();
$permissions = require __DIR__ . '/../config/permissions.php';
$allowedModules = $user ? ($user['role'] === 'admin' ? ['patients','appointments','staff','payroll','financial','inventory','referral','reports','audit','created_account','analytics'] : ($permissions[$user['role']] ?? [])) : [];

$navItems = [
    'patients' => ['label' => 'Patients', 'icon' => '♧', 'group' => 'Care'],
    'appointments' => ['label' => 'Appointments & Queue', 'icon' => '▦', 'group' => 'Care'],
    'referral' => ['label' => 'Referrals', 'icon' => '⇢', 'group' => 'Care'],
    'inventory' => ['label' => 'Medicine & Inventory', 'icon' => '✚', 'group' => 'Operations'],
    'staff' => ['label' => 'Staff & Schedule', 'icon' => '♙', 'group' => 'Operations'],
    'payroll' => ['label' => 'Payroll', 'icon' => '₱', 'group' => 'Administration'],
    'financial' => ['label' => 'Financial', 'icon' => '◫', 'group' => 'Administration'],
    'reports' => ['label' => 'Reports & Insights', 'icon' => '▥', 'group' => 'Administration'],
    'audit' => ['label' => 'Audit Trail', 'icon' => '◷', 'group' => 'Administration'],
    'created_account' => ['label' => 'Created Accounts', 'icon' => '◐', 'group' => 'Administration'],
    'analytics' => ['label' => 'AI Peak-Hour Analytics', 'icon' => '◒', 'group' => 'Administration'],
];
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$isDashboard = $currentPath === '/' || $currentPath === '/index.php';
$currentModule = null;
foreach ($navItems as $key => $item) {
    if (strpos($currentPath, '/modules/' . $key . '/') === 0) { $currentModule = $key; break; }
}
$initials = '';
if ($user) {
    $parts = preg_split('/\s+/', trim($user['full_name'] ?? 'User'));
    $initials = strtoupper(substr($parts[0] ?? 'U', 0, 1) . (isset($parts[1]) ? substr($parts[1], 0, 1) : ''));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f4f7fb">
<title><?= htmlspecialchars(($pageTitle ?? APP_NAME) . ' · BHIMS') ?></title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32.png">
<link rel="apple-touch-icon" href="/icons/bhims-icon-192.png">
<meta name="application-name" content="BHIMS">
<link rel="stylesheet" href="/css/style.css">
</head>
<body>
<?php if ($user): ?>
<div class="app-shell">
    <div class="sidebar-scrim" id="navOverlay"></div>
    <aside class="sidebar" id="sideNav" aria-label="Main navigation">
        <a class="brand-lockup" href="/index.php">
            <img class="brand-emblem" src="/images/bhims-emblem.png" alt="BHIMS official emblem">
            <span class="brand-copy"><strong>BHIMS</strong><small>Barangay Health System</small></span>
        </a>
        <div class="sidebar-caption">WORKSPACE</div>
        <nav class="side-nav">
            <a class="nav-link <?= $isDashboard ? 'active' : '' ?>" href="/index.php"><span class="nav-icon">⌂</span><span>Overview</span></a>
            <?php
            $lastGroup = '';
            foreach ($allowedModules as $mod):
                if (!isset($navItems[$mod])) continue;
                $item = $navItems[$mod];
                if ($item['group'] !== $lastGroup):
                    $lastGroup = $item['group']; ?>
                    <div class="nav-section"><?= htmlspecialchars(strtoupper($lastGroup)) ?></div>
                <?php endif; ?>
                <a class="nav-link <?= $currentModule === $mod ? 'active' : '' ?>" href="/modules/<?= rawurlencode($mod) ?>/index.php">
                    <span class="nav-icon"><?= htmlspecialchars($item['icon']) ?></span><span><?= htmlspecialchars($item['label']) ?></span>
                    <?php if ($currentModule === $mod): ?><span class="active-dot"></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-bottom">
            <div class="privacy-note"><span class="privacy-icon">✓</span><span><strong>Protected workspace</strong><small>Access is role-restricted</small></span></div>
            <div class="sidebar-user">
                <span class="avatar"><?= htmlspecialchars($initials) ?></span>
                <span class="user-meta"><strong><?= htmlspecialchars($user['full_name']) ?></strong><small><?= htmlspecialchars(ucfirst($user['role'])) ?></small></span>
                <form method="post" action="/logout.php" class="logout-form">
                    <?= csrfField() ?>
                    <button type="submit" class="icon-button" aria-label="Log out" title="Log out">↗</button>
                </form>
            </div>
        </div>
    </aside>
    <div class="main-shell">
        <header class="topbar">
            <div class="topbar-start">
                <button type="button" class="icon-button menu-button" id="navToggle" aria-label="Open navigation">☰</button>
                <div class="breadcrumb"><span>Workspace</span><b>/</b><strong><?= htmlspecialchars($pageTitle ?? 'Overview') ?></strong></div>
            </div>
            <div class="topbar-actions">
                <label class="global-search"><span>⌕</span><input type="search" id="tableSearch" placeholder="Search this page..." aria-label="Search visible records"><kbd>/</kbd></label>
                
<button
    type="button"
    class="icon-button theme-toggle"
    id="themeToggle"
    aria-label="Switch to dark mode"
    aria-pressed="false"
    title="Switch theme"
>
    <span class="theme-glyph" aria-hidden="true">☾</span>
</button>

                <div class="topbar-user"><span class="avatar avatar-small"><?= htmlspecialchars($initials) ?></span><span><?= htmlspecialchars($user['full_name']) ?></span></div>
            </div>
        </header>
        <main class="content">
<?php endif; ?>
