<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../includes/auth.php';
requireRole(['admin']);

$pdo = getDB();
$user = currentUser();
$pageTitle = 'Created Accounts';
$message = '';
$error = '';

function createdAccountEscape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfRequest();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'create') {
            $fullName = trim((string)($_POST['full_name'] ?? ''));
            $username = trim((string)($_POST['username'] ?? ''));
            $emailInput = trim((string)($_POST['email'] ?? ''));
            $email = $emailInput === '' ? null : $emailInput;
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            $password = (string)($_POST['password'] ?? '');

            if ($fullName === '' || mb_strlen($fullName) > 150) {
                throw new RuntimeException('Enter the staff member full name (maximum 150 characters).');
            }
            if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
                throw new RuntimeException('Username must be 3–50 characters and may contain letters, numbers, dots, underscores, or hyphens.');
            }
            if ($email !== null && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) {
                throw new RuntimeException('Enter a valid email address or leave it blank.');
            }
            if (!$roleId) {
                throw new RuntimeException('Select a staff role.');
            }
            if (strlen($password) < 12 || strlen($password) > 128) {
                throw new RuntimeException('Initial password must be at least 12 characters long.');
            }

            $roleStmt = $pdo->prepare("SELECT id, name FROM roles WHERE id = ? AND name <> 'admin' LIMIT 1");
            $roleStmt->execute([$roleId]);
            $role = $roleStmt->fetch();
            if (!$role) {
                throw new RuntimeException('The selected role is unavailable. Administrator accounts cannot be created from this module.');
            }

            $check = $pdo->prepare('SELECT id FROM users WHERE username = ? OR (? IS NOT NULL AND email = ?) LIMIT 1');
            $check->execute([$username, $email, $email]);
            if ($check->fetch()) {
                throw new RuntimeException('That username or email address is already assigned to an account.');
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $insert = $pdo->prepare(
                "INSERT INTO users (username, password_hash, role_id, staff_id, full_name, email, status)
                 VALUES (?, ?, ?, NULL, ?, ?, 'active')"
            );
            $insert->execute([$username, $hash, (int)$role['id'], $fullName, $email]);

            $newId = (int)$pdo->lastInsertId();
            logAction('CREATE', 'created_account', $newId, 'Administrator created staff account for role ' . $role['name'] . '.');
            $message = 'Staff account created successfully. Give the staff member their username and initial password through a secure channel.';
            $_POST = [];
        } elseif ($action === 'update_access') {
            $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $newRoleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            $newStatus = (string)($_POST['status'] ?? '');

            if (!$targetId || $targetId === (int)$user['id']) {
                throw new RuntimeException('You cannot change your own account from this module.');
            }
            if (!in_array($newStatus, ['active', 'disabled'], true)) {
                throw new RuntimeException('Invalid account status.');
            }

            $targetStmt = $pdo->prepare(
                'SELECT u.id, u.username, u.status, r.name AS role_name
                 FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?'
            );
            $targetStmt->execute([$targetId]);
            $target = $targetStmt->fetch();
            if (!$target) {
                throw new RuntimeException('Staff account not found.');
            }
            if ($target['role_name'] === 'admin') {
                throw new RuntimeException('Administrator accounts cannot be modified here.');
            }

            $roleStmt = $pdo->prepare("SELECT id, name FROM roles WHERE id = ? AND name <> 'admin' LIMIT 1");
            $roleStmt->execute([$newRoleId]);
            $newRole = $roleStmt->fetch();
            if (!$newRole) {
                throw new RuntimeException('Select a valid non-administrator role.');
            }

            $update = $pdo->prepare('UPDATE users SET role_id = ?, status = ? WHERE id = ?');
            $update->execute([(int)$newRole['id'], $newStatus, $targetId]);
            logAction('UPDATE', 'created_account', $targetId, 'Administrator updated staff role/status.');
            $message = 'Staff account permissions and status updated.';
        } else {
            throw new RuntimeException('Unknown account action.');
        }
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            $error = 'That username or email address is already in use.';
        } else {
            error_log('BHIMS created account database error: ' . $e->getMessage());
            $error = 'The account could not be saved. Check the application log or contact the system administrator.';
        }
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}

$roles = $pdo->query("SELECT id, name, description FROM roles WHERE name <> 'admin' ORDER BY name")->fetchAll();
$accounts = $pdo->query(
    'SELECT u.id, u.username, u.full_name, u.email, u.status, u.created_at,
            r.name AS role_name, r.id AS role_id
     FROM users u JOIN roles r ON r.id = u.role_id
     ORDER BY u.created_at DESC, u.id DESC'
)->fetchAll();

require __DIR__ . '/../../../includes/header.php';
?>
<div class="section-heading">
    <div>
        <span class="eyebrow">ADMINISTRATION</span>
        <h2>Staff Accounts</h2>
        <p>Create individual staff logins and assign each account an existing BHIMS role. This module is separate from the Overview.</p>
    </div>
</div>

<?php if ($message): ?><div class="success" role="status"><?= createdAccountEscape($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="error" role="alert"><?= createdAccountEscape($error) ?></div><?php endif; ?>

<div class="card">
    <h3>Create Staff Account</h3>
    <p>Each staff member gets a separate username and password. Their selected role controls which BHIMS modules they can access.</p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create">
        <div class="grid">
            <div>
                <label for="full_name">Staff member full name</label>
                <input id="full_name" name="full_name" maxlength="150" required value="<?= createdAccountEscape((string)($_POST['full_name'] ?? '')) ?>">
            </div>
            <div>
                <label for="username">Username</label>
                <input id="username" name="username" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" autocomplete="off" required value="<?= createdAccountEscape((string)($_POST['username'] ?? '')) ?>">
            </div>
            <div>
                <label for="email">Email address (optional)</label>
                <input id="email" type="email" name="email" maxlength="254" autocomplete="off" value="<?= createdAccountEscape((string)($_POST['email'] ?? '')) ?>">
            </div>
            <div>
                <label for="role_id">Assign role</label>
                <select id="role_id" name="role_id" required>
                    <option value="">Select staff role</option>
                    <?php foreach ($roles as $role): ?>
                        <option value="<?= (int)$role['id'] ?>" <?= (string)($_POST['role_id'] ?? '') === (string)$role['id'] ? 'selected' : '' ?>>
                            <?= createdAccountEscape(ucwords(str_replace('_', ' ', $role['name']))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="grid-column:1/-1">
                <label for="password">Initial password</label>
                <input id="password" type="password" name="password" minlength="12" maxlength="128" autocomplete="new-password" required>
                <small>Use at least 12 characters. Give the initial password to the staff member privately. Do not send it in a group chat.</small>
            </div>
        </div>
        <button type="submit">Create Staff Account <span>→</span></button>
    </form>
</div>

<div class="section-heading">
    <div><span class="eyebrow">ACCOUNT DIRECTORY</span><h2>Existing Staff Accounts</h2><p>Change a staff member's role or disable their access when necessary.</p></div>
</div>
<div class="table-wrap">
<table>
    <thead><tr><th>Staff member</th><th>Username</th><th>Email</th><th>Role</th><th>Status</th><th>Update access</th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $account): ?>
        <tr>
            <td><?= createdAccountEscape($account['full_name']) ?></td>
            <td><?= createdAccountEscape($account['username']) ?></td>
            <td><?= createdAccountEscape($account['email'] ?? '—') ?></td>
            <td><?= createdAccountEscape(ucwords(str_replace('_', ' ', $account['role_name']))) ?></td>
            <td><?= createdAccountEscape(ucfirst($account['status'])) ?></td>
            <td>
                <?php if ($account['role_name'] === 'admin' || (int)$account['id'] === (int)$user['id']): ?>
                    <small>Protected account</small>
                <?php else: ?>
                    <form method="post" class="account-access-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_access">
                        <input type="hidden" name="user_id" value="<?= (int)$account['id'] ?>">
                        <select name="role_id" aria-label="Role for <?= createdAccountEscape($account['username']) ?>" required>
                            <?php foreach ($roles as $role): ?>
                                <option value="<?= (int)$role['id'] ?>" <?= (int)$role['id'] === (int)$account['role_id'] ? 'selected' : '' ?>>
                                    <?= createdAccountEscape(ucwords(str_replace('_', ' ', $role['name']))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="status" aria-label="Status for <?= createdAccountEscape($account['username']) ?>" required>
                            <option value="active" <?= $account['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="disabled" <?= $account['status'] === 'disabled' ? 'selected' : '' ?>>Disabled</option>
                        </select>
                        <button type="submit">Save</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$accounts): ?><tr><td colspan="6">No staff accounts found.</td></tr><?php endif; ?>
    </tbody>
</table>
</div>

<div class="dashboard-note">
    <span class="note-icon">✓</span>
    <span><strong>Account security</strong><small>Accounts are created active. Disabling an account prevents future sign-ins. Existing sessions should be signed out separately. Password reset and forced first-login password change are not included in this initial version.</small></span>
</div>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
