<?php
require_once __DIR__ . '/../includes/auth.php';
if (currentUser()) { header('Location: /index.php'); exit; }
$error = '';
$otpPending = isset($_SESSION['pending_admin_otp']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfRequest();
    if (isset($_POST['admin_otp'])) {
        if (verifyAdminOtp(trim((string)($_POST['otp_code'] ?? '')))) {
            header('Location: /index.php'); exit;
        }
        $error = 'The verification code is invalid or expired. Please try again or restart sign-in.';
        $otpPending = isset($_SESSION['pending_admin_otp']);
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $turnstileToken = $_POST['cf-turnstile-response'] ?? '';
        $localDevelopmentBypass = APP_ENV !== 'production' && TURNSTILE_SITE_KEY === '' && TURNSTILE_SECRET_KEY === '';
        if (!$localDevelopmentBypass && (!is_string($turnstileToken) || !verifyTurnstileToken($turnstileToken))) {
            logAction('LOGIN_CAPTCHA_FAILED', 'auth', null, 'Login blocked because human verification failed.');
            $error = 'Human verification failed. Please complete the security check and try again.';
        } else {
            $result = login($username, $password);
            if ($result === 'success') { header('Location: /index.php'); exit; }
            if ($result === 'otp') { $otpPending = true; }
            elseif ($result === 'email_missing') { $error = 'Administrator account has no registered email. Contact the system administrator.'; }
            elseif ($result === 'email_failed') { $error = 'We could not send your verification code. Please contact the system administrator.'; }
            elseif ($result === 'otp_rate_limited') { $error = 'A verification code was recently sent or the sending limit was reached. Please wait before trying again.'; }
            else { $error = 'Invalid username or password.'; }
        }
    }
}
$pageTitle = 'Sign in';
require __DIR__ . '/../includes/header.php';
?>
<div class="login-page">
    <div class="login-aside">
        <div class="login-brand"><img class="login-emblem" src="/images/bhims-emblem.png" alt="BHIMS official emblem"><strong>BHIMS</strong></div>
        <div class="login-message"><span class="eyebrow">COMMUNITY HEALTH, CONNECTED</span><h2>Better organized care starts here.</h2><p>A shared workspace for barangay health teams to coordinate everyday services and support the community.</p></div>
        <div class="login-aside-foot"><span class="live-dot"></span> Secure health center workspace</div>
        <div class="login-decoration"><span>+</span><i></i><b></b></div>
    </div>
    <div class="login-main">
        <div class="login-wrap">
            <span class="eyebrow">WELCOME BACK</span>
            <h1>Sign in to BHIMS</h1>
            <p class="login-subtitle">Enter your account details to continue to your workspace.</p>
            <?php if ($error): ?><div class="error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <?php if ($otpPending): ?>
                <p class="login-subtitle">A six-digit verification code was sent to the email registered to this administrator account. The code expires in 10 minutes.</p>
                <form method="post" autocomplete="one-time-code">
                    <?= csrfField() ?>
                    <input type="hidden" name="admin_otp" value="1">
                    <label for="otp_code">Administrator verification code</label>
                    <input id="otp_code" type="text" name="otp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="Enter 6-digit code" autocomplete="one-time-code" required autofocus>
                    <button type="submit">Verify and sign in <span>→</span></button>
                </form>
            <?php else: ?>
                <form method="post" autocomplete="on">
                    <?= csrfField() ?>
                    <label for="username">Username</label>
                    <input id="username" type="text" name="username" placeholder="Enter your username" autocomplete="username" required autofocus>
                    <label for="password">Password</label>
                    <input id="password" type="password" name="password" placeholder="Enter your password" autocomplete="current-password" required>
                    <?php if (TURNSTILE_SITE_KEY !== ''): ?>
                        <div class="turnstile-wrap"><div class="cf-turnstile" data-sitekey="<?= htmlspecialchars(TURNSTILE_SITE_KEY, ENT_QUOTES, 'UTF-8') ?>" data-theme="light" data-size="flexible"></div></div>
                    <?php elseif (APP_ENV !== 'production'): ?>
                        <div class="login-security" role="status">Human verification is not configured in this development environment.</div>
                    <?php endif; ?>
                    <button type="submit">Sign in to workspace <span>→</span></button>
                </form>
            <?php endif; ?>
            <div class="login-security"><span>✓</span> Your access is protected by account permissions.</div>
        </div>
        <footer class="login-footer">BHIMS · Barangay Health Information &amp; Management System</footer>
    </div>
</div>
<?php if (TURNSTILE_SITE_KEY !== ''): ?><script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
