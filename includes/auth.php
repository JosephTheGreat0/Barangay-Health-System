<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/mailer.php';

function currentUser(): ?array {
    return $_SESSION['user'] ?? null;
}

function csrfToken(): string {
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrfField(): string {
    return '<input type="hidden" name="_csrf" value="' .
        htmlspecialchars(csrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
}

function verifyCsrfRequest(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $provided = $_POST['_csrf'] ?? '';
    $expected = $_SESSION['_csrf'] ?? '';
    if (!is_string($provided) || !is_string($expected) ||
        $expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        exit('Request rejected. Refresh the page and try again.');
    }
}

function requireLogin(): void {
    if (!currentUser()) {
        header('Location: /login.php');
        exit;
    }
}

function requireModule(string $module): void {
    requireLogin();
    verifyCsrfRequest();
    $user = currentUser();
    if ($user['role'] === 'admin') return;
    $permissions = require __DIR__ . '/../config/permissions.php';
    $allowed = $permissions[$user['role']] ?? [];
    if (!in_array($module, $allowed, true)) {
        http_response_code(403);
        exit('403 - Access denied.');
    }
}

function requireRole(array $roles): void {
    requireLogin();
    verifyCsrfRequest();
    $user = currentUser();
    if (!in_array($user['role'], $roles, true) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit('403 - Access denied.');
    }
}


/** Verify a Cloudflare Turnstile token on the server. Fails closed when configured. */
function verifyTurnstileToken(string $token): bool {
    if (TURNSTILE_SECRET_KEY === '' || $token === '' || strlen($token) > 2048) {
        return false;
    }
    if (!function_exists('curl_init')) {
        error_log('BHIMS Turnstile verification unavailable: PHP cURL extension is missing.');
        return false;
    }

    $payload = [
        'secret' => TURNSTILE_SECRET_KEY,
        'response' => $token,
    ];
    // Do not send REMOTE_ADDR: behind Cloudflare Tunnel it may be an internal proxy address.
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($body === false || $httpCode !== 200) {
        error_log('BHIMS Turnstile verification request failed: HTTP ' . $httpCode . ($curlError !== '' ? ' / ' . $curlError : ''));
        return false;
    }

    $result = json_decode($body, true);
    if (!is_array($result) || ($result['success'] ?? false) !== true) {
        return false;
    }

    // Optional hostname allowlist. Set TURNSTILE_ALLOWED_HOSTNAMES to comma-separated hostnames.
    if (TURNSTILE_ALLOWED_HOSTNAMES !== '') {
        $allowed = array_filter(array_map('trim', explode(',', strtolower(TURNSTILE_ALLOWED_HOSTNAMES))));
        $hostname = strtolower((string)($result['hostname'] ?? ''));
        if ($hostname === '' || !in_array($hostname, $allowed, true)) {
            error_log('BHIMS Turnstile verification rejected an unexpected hostname.');
            return false;
        }
    }

    return true;
}

function login(string $username, string $password): string {
    $pdo = getDB();
    $username = trim($username);
    if ($username === '' || strlen($username) > 50 || strlen($password) > 1024) return 'failed';

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ipKey = hash_hmac('sha256', 'ip|' . $ip, APP_KEY ?: 'development-only');
    $accountKey = hash_hmac('sha256', 'account|' . strtolower($username), APP_KEY ?: 'development-only');
    $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)')->execute();
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE attempt_key IN (?,?) AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)');
    $countStmt->execute([$ipKey, $accountKey]);
    if ((int)$countStmt->fetchColumn() >= 10) return 'failed';

    $stmt = $pdo->prepare("SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON u.role_id = r.id WHERE u.username = ? AND u.status = 'active'");
    $stmt->execute([$username]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($password, $row['password_hash'])) {
        $attempt = $pdo->prepare('INSERT INTO login_attempts (attempt_key) VALUES (?)');
        $attempt->execute([$ipKey]); $attempt->execute([$accountKey]);
        logAction('LOGIN_FAILED', 'auth', null, 'Failed login attempt.');
        return 'failed';
    }

    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        $rehash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$rehash, $row['id']]);
    }

    // Administrator accounts must have a registered email and complete a one-time code.
    if ($row['role_name'] === 'admin') {
        if (empty($row['email']) || !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            logAction('ADMIN_OTP_UNAVAILABLE', 'auth', (int)$row['id'], 'Administrator login blocked: no valid registered email.');
            return 'email_missing';
        }
        // Limit OTP delivery to prevent accidental or abusive email bursts.
        $pdo->prepare('DELETE FROM admin_otp_send_events WHERE sent_at < (NOW() - INTERVAL 7 DAY)')->execute();
        $limitStmt = $pdo->prepare('SELECT COUNT(*) FROM admin_otp_send_events WHERE user_id=? AND sent_at >= (NOW() - INTERVAL 1 HOUR)');
        $limitStmt->execute([$row['id']]);
        $userSends = (int)$limitStmt->fetchColumn();
        $globalSends = (int)$pdo->query('SELECT COUNT(*) FROM admin_otp_send_events WHERE sent_at >= (NOW() - INTERVAL 1 HOUR)')->fetchColumn();
        $cooldownStmt = $pdo->prepare('SELECT COUNT(*) FROM admin_otp_send_events WHERE user_id=? AND sent_at >= (NOW() - INTERVAL ' . ADMIN_OTP_RESEND_COOLDOWN_SECONDS . ' SECOND)');
        $cooldownStmt->execute([$row['id']]);
        if ((int)$cooldownStmt->fetchColumn() > 0 || $userSends >= ADMIN_OTP_MAX_PER_USER_HOUR || $globalSends >= ADMIN_OTP_MAX_SYSTEM_HOUR) {
            logAction('ADMIN_OTP_RATE_LIMITED', 'auth', (int)$row['id'], 'Administrator OTP email request was rate limited.');
            return 'otp_rate_limited';
        }
        // Record the attempt before sending, so provider failures also count toward the limit.
        $pdo->prepare('INSERT INTO admin_otp_send_events (user_id) VALUES (?)')->execute([$row['id']]);
        $code = (string) random_int(100000, 999999);
        $pdo->prepare('DELETE FROM admin_login_otps WHERE user_id=?')->execute([$row['id']]);
        $insert = $pdo->prepare('INSERT INTO admin_login_otps (user_id, code_hash, expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL ? MINUTE))');
        $insert->execute([$row['id'], password_hash($code, PASSWORD_DEFAULT), ADMIN_OTP_TTL_MINUTES]);
        $html = '<p>Hello ' . htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') . ',</p><p>Your BHIMS administrator sign-in code is:</p><p style="font-size:28px;font-weight:bold;letter-spacing:8px">' . $code . '</p><p>This code expires in ' . ADMIN_OTP_TTL_MINUTES . ' minutes. If you did not attempt to sign in, change your password and contact your system administrator.</p>';
        $text = "Your BHIMS administrator sign-in code is: {$code}\nIt expires in " . ADMIN_OTP_TTL_MINUTES . " minutes.";
        if (!sendBhimsMail($row['email'], $row['full_name'], 'Your BHIMS administrator verification code', $html, $text)) {
            $pdo->prepare('DELETE FROM admin_login_otps WHERE user_id=?')->execute([$row['id']]);
            logAction('ADMIN_OTP_EMAIL_FAILED', 'auth', (int)$row['id'], 'Administrator login blocked because OTP email could not be delivered.');
            return 'email_failed';
        }
        $_SESSION['pending_admin_otp'] = ['user_id'=>(int)$row['id'], 'username'=>$row['username'], 'created'=>time()];
        logAction('ADMIN_OTP_SENT', 'auth', (int)$row['id'], 'Administrator OTP sent to registered email.');
        return 'otp';
    }

    completeLogin($row);
    return 'success';
}

function completeLogin(array $row): void {
    $pdo = getDB();
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    $_SESSION['user'] = [
        'id'=>(int)$row['id'], 'username'=>$row['username'], 'full_name'=>$row['full_name'],
        'role'=>$row['role_name'], 'staff_id'=>$row['staff_id'] !== null ? (int)$row['staff_id'] : null,
    ];
    $pdo->prepare('DELETE FROM login_attempts WHERE attempt_key IN (?,?)')->execute([
        hash_hmac('sha256', 'ip|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), APP_KEY ?: 'development-only'),
        hash_hmac('sha256', 'account|' . strtolower($row['username']), APP_KEY ?: 'development-only')
    ]);
    $pdo->prepare('UPDATE users SET last_login=NOW() WHERE id=?')->execute([$row['id']]);
    logAction('LOGIN', 'auth', null, 'Successful login.');
    if (($row['role_name'] ?? '') === 'admin' && !empty($row['email'])) {
        $when = date('Y-m-d H:i:s');
        $html = '<p>Hello ' . htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') . ',</p><p>Your BHIMS administrator account was successfully signed in.</p><p><strong>Account:</strong> ' . htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8') . '<br><strong>Time:</strong> ' . $when . '</p><p>If this was not you, change your password and notify your system administrator immediately.</p>';
        $text = "Your BHIMS administrator account {$row['username']} was signed in at {$when}. If this was not you, change your password.";
        if (!sendBhimsMail($row['email'], $row['full_name'], 'BHIMS administrator login notification', $html, $text)) {
            logAction('ADMIN_LOGIN_NOTICE_FAILED', 'auth', (int)$row['id'], 'Login notification email could not be delivered.');
        }
    }
}

function verifyAdminOtp(string $code): bool {
    $pending = $_SESSION['pending_admin_otp'] ?? null;
    if (!is_array($pending) || time() - (int)($pending['created'] ?? 0) > ADMIN_OTP_TTL_MINUTES * 60 || !preg_match('/^[0-9]{6}$/', $code)) return false;
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT o.*, u.*, r.name AS role_name FROM admin_login_otps o JOIN users u ON u.id=o.user_id JOIN roles r ON r.id=u.role_id WHERE o.user_id=? AND o.expires_at > NOW() AND u.status='active'");
    $stmt->execute([(int)$pending['user_id']]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['attempts'] >= 5 || !password_verify($code, $row['code_hash'])) {
        if ($row) $pdo->prepare('UPDATE admin_login_otps SET attempts=attempts+1 WHERE user_id=?')->execute([$row['user_id']]);
        logAction('ADMIN_OTP_FAILED', 'auth', (int)$pending['user_id'], 'Administrator OTP verification failed.');
        return false;
    }
    $pdo->prepare('DELETE FROM admin_login_otps WHERE user_id=?')->execute([$row['user_id']]);
    unset($_SESSION['pending_admin_otp']);
    completeLogin($row);
    return true;
}

function logout(): void {
    if (currentUser()) {
        logAction('LOGOUT', 'auth', null, 'User logged out.');
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?: '/',
            'domain' => $params['domain'] ?? '',
            'secure' => (bool)$params['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}
