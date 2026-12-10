<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
requireModule('patients');

$pdo = getDB();
$user = currentUser();
$isAdmin = ($user['role'] ?? '') === 'admin';
$msg = '';
$error = '';
$fields = [
    'first_name' => ['label'=>'First Name','max'=>100],
    'last_name' => ['label'=>'Last Name','max'=>100],
    'birthdate' => ['label'=>'Birthdate','max'=>10],
    'sex' => ['label'=>'Sex','max'=>6],
    'contact_number' => ['label'=>'Contact Number','max'=>30],
    'philhealth_no' => ['label'=>'PhilHealth No.','max'=>30],
    'guardian_name' => ['label'=>'Guardian Name','max'=>150],
    'address' => ['label'=>'Address','max'=>255],
];
$h = static fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    $firstName = trim((string)($_POST['first_name'] ?? ''));
    $lastName = trim((string)($_POST['last_name'] ?? ''));
    $birthdate = trim((string)($_POST['birthdate'] ?? ''));
    $sex = (string)($_POST['sex'] ?? '');
    $address = trim((string)($_POST['address'] ?? ''));
    $contact = trim((string)($_POST['contact_number'] ?? ''));
    $philhealth = trim((string)($_POST['philhealth_no'] ?? ''));
    $guardian = trim((string)($_POST['guardian_name'] ?? ''));
    $dateObj = $birthdate === '' ? null : DateTime::createFromFormat('!Y-m-d', $birthdate);
    $validBirthdate = $birthdate === '' || ($dateObj && $dateObj->format('Y-m-d') === $birthdate);
    if ($firstName === '' || $lastName === '' || strlen($firstName) > 100 || strlen($lastName) > 100 ||
        !in_array($sex, ['male','female'], true) || !$validBirthdate ||
        strlen($address) > 255 || strlen($contact) > 30 || strlen($philhealth) > 30 || strlen($guardian) > 150) {
        $error = 'Please check the patient information and try again.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO patients (first_name,last_name,birthdate,sex,address,contact_number,philhealth_no,guardian_name,created_by) VALUES (?,?,?,?,?,?,?,?,?)");
        $stmt->execute([$firstName,$lastName,$birthdate ?: null,$sex,$address,$contact,$philhealth,$guardian,$user['id']]);
        $newId = (int)$pdo->lastInsertId();
        logAction('CREATE','patients',$newId,'Registered patient record.');
        $msg = 'Patient registered.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'request_correction') {
        $patientId = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT) ?: 0;
        $field = (string)($_POST['field_name'] ?? '');
        $proposed = trim((string)($_POST['proposed_value'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($patientId < 1 || !isset($fields[$field]) || $reason === '' || strlen($reason) > 1000 || strlen($proposed) > $fields[$field]['max']) {
            $error = 'Please complete the correction request with valid information.';
        } else {
            $stmt = $pdo->prepare('SELECT * FROM patients WHERE id=? AND archived_at IS NULL');
            $stmt->execute([$patientId]);
            $patient = $stmt->fetch();
            if (!$patient) {
                $error = 'Patient record not found.';
            } else {
                $current = (string)($patient[$field] ?? '');
                if ($proposed === $current) {
                    $error = 'The proposed value is the same as the current value.';
                } elseif ($field === 'sex' && !in_array($proposed, ['male','female'], true)) {
                    $error = 'Please select a valid sex value.';
                } elseif ($field === 'birthdate' && $proposed !== '' && (!DateTime::createFromFormat('!Y-m-d', $proposed) || DateTime::createFromFormat('!Y-m-d', $proposed)->format('Y-m-d') !== $proposed)) {
                    $error = 'Please enter a valid birthdate.';
                } else {
                    $stmt = $pdo->prepare("INSERT INTO patient_correction_requests (patient_id, requested_by, field_name, current_value, proposed_value, reason) VALUES (?,?,?,?,?,?)");
                    $stmt->execute([$patientId, (int)$user['id'], $field, $current, $proposed, $reason]);
                    $requestId = (int)$pdo->lastInsertId();
                    logAction('CORRECTION_REQUEST', 'patients', $patientId, 'Submitted patient record correction request #' . $requestId . ' for ' . $fields[$field]['label'] . '.');
                    $msg = 'Correction request submitted for Admin review. The patient record has not been changed.';
                }
            }
        }
    } elseif (in_array($action, ['approve_correction','reject_correction'], true) && $isAdmin) {
        $requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT) ?: 0;
        $decisionNote = trim((string)($_POST['decision_note'] ?? ''));
        $stmt = $pdo->prepare("SELECT * FROM patient_correction_requests WHERE id=? AND status='pending' FOR UPDATE");
        try {
            $pdo->beginTransaction();
            $stmt->execute([$requestId]);
            $request = $stmt->fetch();
            if (!$request) {
                $error = 'This correction request is no longer pending.';
            } elseif ((int)$request['requested_by'] === (int)$user['id']) {
                $error = 'You cannot approve or reject your own correction request. Another Admin must review it.';
            } elseif ($action === 'approve_correction') {
                $field = $request['field_name'];
                if (!isset($fields[$field])) {
                    throw new RuntimeException('Invalid correction field.');
                }
                $allowedColumns = array_keys($fields);
                if (!in_array($field, $allowedColumns, true)) {
                    throw new RuntimeException('Invalid correction field.');
                }
                $value = $request['proposed_value'];
                if ($field === 'birthdate' && $value === '') $value = null;
                $update = $pdo->prepare("UPDATE patients SET `$field`=? WHERE id=? AND archived_at IS NULL");
                $update->execute([$value, (int)$request['patient_id']]);
                if ($update->rowCount() < 1) {
                    // A value may already match; confirm that the patient still exists.
                    $check = $pdo->prepare('SELECT id FROM patients WHERE id=? AND archived_at IS NULL');
                    $check->execute([(int)$request['patient_id']]);
                    if (!$check->fetchColumn()) throw new RuntimeException('Patient record is unavailable.');
                }
                $pdo->prepare("UPDATE patient_correction_requests SET status='approved', reviewed_by=?, reviewed_at=NOW(), decision_note=? WHERE id=?")
                    ->execute([(int)$user['id'], $decisionNote, $requestId]);
                logAction('CORRECTION_APPROVED', 'patients', (int)$request['patient_id'], 'Approved patient correction request #' . $requestId . '.');
                $msg = 'Correction approved and patient record updated.';
            } else {
                $pdo->prepare("UPDATE patient_correction_requests SET status='rejected', reviewed_by=?, reviewed_at=NOW(), decision_note=? WHERE id=?")
                    ->execute([(int)$user['id'], $decisionNote, $requestId]);
                logAction('CORRECTION_REJECTED', 'patients', (int)$request['patient_id'], 'Rejected patient correction request #' . $requestId . '.');
                $msg = 'Correction request rejected. Patient record was not changed.';
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error === '') $error = 'Unable to process the correction request. Please refresh and try again.';
            error_log('BHIMS patient correction review failed: ' . $e->getMessage());
        }
    } elseif ($action === 'archive') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?: 0;
        if ($id < 1) { http_response_code(400); exit('Invalid patient ID.'); }
        $pdo->prepare('UPDATE patients SET archived_at=NOW() WHERE id=? AND archived_at IS NULL')->execute([$id]);
        logAction('ARCHIVE','patients',$id,'Archived patient record.');
        header('Location: /modules/patients/index.php'); exit;
    }
}

$patients = $pdo->query("SELECT id, first_name, last_name, birthdate, sex, address, contact_number, philhealth_no, guardian_name, created_at FROM patients WHERE archived_at IS NULL ORDER BY created_at DESC")->fetchAll();
if ($isAdmin) {
    $requests = $pdo->query("SELECT r.*, p.first_name, p.last_name, u.full_name AS requester_name FROM patient_correction_requests r JOIN patients p ON p.id=r.patient_id JOIN users u ON u.id=r.requested_by WHERE r.status='pending' ORDER BY r.created_at ASC")->fetchAll();
    $myRequests = [];
} else {
    $stmt = $pdo->prepare("SELECT r.*, p.first_name, p.last_name, reviewer.full_name AS reviewer_name FROM patient_correction_requests r JOIN patients p ON p.id=r.patient_id LEFT JOIN users reviewer ON reviewer.id=r.reviewed_by WHERE r.requested_by=? ORDER BY r.created_at DESC LIMIT 50");
    $stmt->execute([(int)$user['id']]);
    $myRequests = $stmt->fetchAll();
    $requests = [];
}
$pageTitle = 'Patients';
require __DIR__ . '/../../../includes/header.php';
?>
<h2>Patient Records</h2>
<p>View complete patient information and request corrections through an Admin-reviewed process.</p>
<?php if ($msg): ?><div class="success"><?= $h($msg) ?></div><?php endif; ?>
<?php if ($error): ?><div class="error"><?= $h($error) ?></div><?php endif; ?>

<div class="card">
    <h3>Register New Patient</h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add">
        <div class="grid">
            <div><label>First Name</label><input name="first_name" required maxlength="100"></div>
            <div><label>Last Name</label><input name="last_name" required maxlength="100"></div>
            <div><label>Birthdate</label><input type="date" name="birthdate"></div>
            <div><label>Sex</label><select name="sex" required><option value="male">Male</option><option value="female">Female</option></select></div>
            <div><label>Contact Number</label><input name="contact_number" maxlength="30"></div>
            <div><label>PhilHealth No.</label><input name="philhealth_no" maxlength="30"></div>
            <div><label>Guardian Name</label><input name="guardian_name" maxlength="150"></div>
            <div><label>Address</label><input name="address" maxlength="255"></div>
        </div>
        <button type="submit">Register Patient</button>
    </form>
</div>

<?php if ($isAdmin && $requests): ?>
<section class="card">
    <h3>Patient Correction Requests <span class="badge badge-low"><?= count($requests) ?> pending</span></h3>
    <p>Review each requested change. Requesters cannot review their own submissions.</p>
    <div class="table-wrap"><table>
        <thead><tr><th>Patient</th><th>Requested By</th><th>Field</th><th>Current</th><th>Proposed</th><th>Reason</th><th>Decision</th></tr></thead>
        <tbody>
        <?php foreach ($requests as $r): ?>
        <tr>
            <td><?= $h($r['last_name'] . ', ' . $r['first_name']) ?></td>
            <td><?= $h($r['requester_name']) ?></td>
            <td><?= $h($fields[$r['field_name']]['label'] ?? $r['field_name']) ?></td>
            <td><?= $h($r['current_value'] === '' ? '—' : $r['current_value']) ?></td>
            <td><?= $h($r['proposed_value'] === '' ? '—' : $r['proposed_value']) ?></td>
            <td><?= $h($r['reason']) ?></td>
            <td>
                <?php if ((int)$r['requested_by'] === (int)$user['id']): ?>
                    <span class="badge badge-low">Self-review blocked</span>
                <?php else: ?>
                    <form method="post" class="patient-decision-form">
                        <?= csrfField() ?><input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                        <input name="decision_note" maxlength="500" placeholder="Decision note" aria-label="Decision note">
                        <button name="action" value="approve_correction" type="submit">Approve</button>
                        <button name="action" value="reject_correction" type="submit" class="btn btn-danger">Reject</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>

<?php if (!$isAdmin && $myRequests): ?>
<section class="card">
    <h3>My Correction Requests</h3>
    <div class="table-wrap"><table><thead><tr><th>Patient</th><th>Field</th><th>Current</th><th>Proposed</th><th>Status</th><th>Admin Note</th></tr></thead><tbody>
    <?php foreach ($myRequests as $r): ?><tr>
        <td><?= $h($r['last_name'] . ', ' . $r['first_name']) ?></td>
        <td><?= $h($fields[$r['field_name']]['label'] ?? $r['field_name']) ?></td>
        <td><?= $h($r['current_value'] === '' ? '—' : $r['current_value']) ?></td>
        <td><?= $h($r['proposed_value'] === '' ? '—' : $r['proposed_value']) ?></td>
        <td><span class="badge <?= $r['status']==='approved'?'badge-ok':'badge-low' ?>"><?= $h(ucfirst($r['status'])) ?></span></td>
        <td><?= $h($r['decision_note'] ?: '—') ?></td>
    </tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<section class="card">
    <h3>Patient Directory</h3>
    <div class="table-wrap"><table>
        <thead><tr><th>ID</th><th>Name</th><th>Sex</th><th>Birthdate</th><th>Complete Details</th><th>Correction Request</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($patients as $p): ?>
        <tr>
            <td>#<?= (int)$p['id'] ?></td>
            <td><?= $h($p['last_name'] . ', ' . $p['first_name']) ?></td>
            <td><?= $h($p['sex']) ?></td>
            <td><?= $h($p['birthdate'] ?: '—') ?></td>
            <td>
                <details class="patient-details"><summary>View details</summary>
                    <dl>
                    <?php foreach (['first_name'=>'First Name','last_name'=>'Last Name','birthdate'=>'Birthdate','sex'=>'Sex','contact_number'=>'Contact Number','philhealth_no'=>'PhilHealth No.','guardian_name'=>'Guardian Name','address'=>'Address'] as $key=>$label): ?>
                        <dt><?= $h($label) ?></dt><dd><?= $h($p[$key] ?: '—') ?></dd>
                    <?php endforeach; ?>
                    </dl>
                </details>
            </td>
            <td>
                <details class="patient-details"><summary>Request correction</summary>
                    <form method="post" class="correction-form">
                        <?= csrfField() ?><input type="hidden" name="action" value="request_correction"><input type="hidden" name="patient_id" value="<?= (int)$p['id'] ?>">
                        <label>Field to correct</label><select name="field_name" required>
                            <?php foreach ($fields as $key=>$meta): ?><option value="<?= $h($key) ?>"><?= $h($meta['label']) ?></option><?php endforeach; ?>
                        </select>
                        <label>Correct information</label>
                        <input name="proposed_value" maxlength="255" required>
                        <label>Reason for correction</label>
                        <textarea name="reason" rows="2" maxlength="1000" required></textarea>
                        <button type="submit">Submit to Admin</button>
                    </form>
                </details>
            </td>
            <td><form method="post" data-confirm="Archive this patient record?"><?= csrfField() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button type="submit" class="btn btn-danger">Archive</button></form></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$patients): ?><tr><td colspan="7">No active patient records found.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
