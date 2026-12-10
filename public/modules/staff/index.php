<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
require_once __DIR__ . '/../../../includes/mailer.php';
requireModule('staff');

$pdo = getDB();
$user = currentUser();
$canManage = in_array($user['role'] ?? '', ['admin', 'hr'], true);
$canFinalize = (($user['role'] ?? '') === 'admin');
if (!$canManage) {
    http_response_code(403);
    exit('You do not have permission to manage staff schedules.');
}
$pageTitle = 'Staff & Schedule';
$notice = '';
$error = '';

function h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function validDate(string $date): bool {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}
function shiftConflict(PDO $pdo, int $staffId, string $date, string $start, string $end, ?int $excludeId = null): array {
    // Treat overnight shifts correctly by comparing complete date/time ranges.
    $startAt = new DateTimeImmutable("$date $start");
    $endAt = new DateTimeImmutable("$date $end");
    if ($endAt <= $startAt) $endAt = $endAt->modify('+1 day');
    $sql = "SELECT id, work_date, shift_start, shift_end FROM staff_schedule
            WHERE staff_id = ? AND schedule_status <> 'cancelled'";
    $params = [$staffId];
    if ($excludeId) { $sql .= " AND id <> ?"; $params[] = $excludeId; }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $conflicts = [];
    foreach ($stmt->fetchAll() as $row) {
        $otherStart = new DateTimeImmutable($row['work_date'].' '.$row['shift_start']);
        $otherEnd = new DateTimeImmutable($row['work_date'].' '.$row['shift_end']);
        if ($otherEnd <= $otherStart) $otherEnd = $otherEnd->modify('+1 day');
        if ($startAt < $otherEnd && $endAt > $otherStart) $conflicts[] = $row;
    }
    return $conflicts;
}
function redirectWeek(string $week): never {
    header('Location: /modules/staff/index.php?week='.rawurlencode($week));
    exit;
}
$week = $_GET['week'] ?? $_POST['week'] ?? date('Y-m-d');
if (!validDate($week)) $week = date('Y-m-d');
$weekStart = new DateTimeImmutable($week);
$weekStart = $weekStart->modify('-'.((int)$weekStart->format('w')).' days');
$weekEnd = $weekStart->modify('+6 days');
$weekStartStr = $weekStart->format('Y-m-d');
$weekEndStr = $weekEnd->format('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfRequest();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add_staff') {
            $stmt = $pdo->prepare("INSERT INTO staff (first_name,last_name,position,contact_number,address,hire_date,daily_rate) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([trim($_POST['first_name'] ?? ''),trim($_POST['last_name'] ?? ''),trim($_POST['position'] ?? ''),trim($_POST['contact_number'] ?? ''),trim($_POST['address'] ?? ''),($_POST['hire_date'] ?? '') ?: null,(float)($_POST['daily_rate'] ?? 0)]);
            logAction('CREATE','staff',(int)$pdo->lastInsertId(),'Added staff member.');
            $notice = 'Staff member added.';
        } elseif ($action === 'save_schedule') {
            $id = (int)($_POST['schedule_id'] ?? 0);
            $staffId = (int)($_POST['staff_id'] ?? 0);
            $date = $_POST['work_date'] ?? '';
            $start = $_POST['shift_start'] ?? '';
            $end = $_POST['shift_end'] ?? '';
            $notes = trim($_POST['notes'] ?? '');
            if (!$staffId || !validDate($date) || !preg_match('/^\d{2}:\d{2}$/',$start) || !preg_match('/^\d{2}:\d{2}$/',$end) || $start === $end) {
                throw new RuntimeException('Please provide a staff member, valid date, and valid start/end times.');
            }
            $staffCheck = $pdo->prepare("SELECT id FROM staff WHERE id=? AND status='active'");
            $staffCheck->execute([$staffId]);
            if (!$staffCheck->fetchColumn()) throw new RuntimeException('Choose an active staff member.');
            if ($id) {
                $old = $pdo->prepare("SELECT schedule_status FROM staff_schedule WHERE id=?");
                $old->execute([$id]);
                $oldStatus = $old->fetchColumn();
                if (!$oldStatus) throw new RuntimeException('Schedule entry not found.');
                if (in_array($oldStatus,['approved','published'],true)) throw new RuntimeException('Approved or published schedules must be returned to draft before editing.');
            }
            $conflicts = shiftConflict($pdo,$staffId,$date,$start,$end,$id ?: null);
            if ($conflicts) {
                $c = $conflicts[0];
                throw new RuntimeException('This employee has an overlapping shift on '.$c['work_date'].' ('.$c['shift_start'].'–'.$c['shift_end'].'). Review the assignment before saving.');
            }
            if ($id) {
                $stmt=$pdo->prepare("UPDATE staff_schedule SET staff_id=?,work_date=?,shift_start=?,shift_end=?,notes=?,schedule_status='draft',reviewed_by=NULL,reviewed_at=NULL,approved_by=NULL,approved_at=NULL,published_by=NULL,published_at=NULL,email_sent_at=NULL,email_status='not_sent' WHERE id=?");
                $stmt->execute([$staffId,$date,$start,$end,$notes,$id]);
                logAction('UPDATE','staff_schedule',$id,'Updated draft staff schedule.');
                $notice='Draft schedule updated.';
            } else {
                $stmt=$pdo->prepare("INSERT INTO staff_schedule (staff_id,work_date,shift_start,shift_end,notes,created_by,schedule_status,email_status) VALUES (?,?,?,?,?,?,'draft','not_sent')");
                $stmt->execute([$staffId,$date,$start,$end,$notes,$user['id']]);
                $id=(int)$pdo->lastInsertId();
                logAction('CREATE','staff_schedule',$id,'Created draft staff schedule.');
                $notice='Schedule saved as draft. No email has been sent.';
            }
        } elseif ($action === 'submit_review') {
            $ids=array_values(array_filter(array_map('intval',$_POST['schedule_ids'] ?? [])));
            if (!$ids) throw new RuntimeException('Select at least one draft schedule to submit for review.');
            $in=implode(',',array_fill(0,count($ids),'?'));
            $stmt=$pdo->prepare("UPDATE staff_schedule SET schedule_status='review',reviewed_by=?,reviewed_at=NOW() WHERE id IN ($in) AND schedule_status='draft'");
            $stmt->execute(array_merge([(int)$user['id']],$ids));
            logAction('UPDATE','staff_schedule',null,'Submitted draft schedules for supervisor review.');
            $notice='Selected schedules submitted for review. No employee emails were sent.';
        } elseif ($action === 'approve_week') {
            if (!$canFinalize) throw new RuntimeException('You are not authorized to approve schedules.');
            $ids=array_values(array_filter(array_map('intval',$_POST['schedule_ids'] ?? [])));
            if (!$ids) throw new RuntimeException('Select schedules for approval.');
            $in=implode(',',array_fill(0,count($ids),'?'));
            $stmt=$pdo->prepare("UPDATE staff_schedule SET schedule_status='approved',approved_by=?,approved_at=NOW() WHERE id IN ($in) AND schedule_status IN ('draft','review')");
            $stmt->execute(array_merge([(int)$user['id']],$ids));
            logAction('APPROVE','staff_schedule',null,'Approved selected staff schedules. Publication is still required before email.');
            $notice='Schedules approved. Employees have not been emailed.';
        } elseif ($action === 'reject_week') {
            if (!$canFinalize) throw new RuntimeException('Only an administrator can reject submitted schedules.');
            $ids=array_values(array_filter(array_map('intval',$_POST['schedule_ids'] ?? [])));
            if (!$ids) throw new RuntimeException('Select schedules to return for revision.');
            $in=implode(',',array_fill(0,count($ids),'?'));
            $stmt=$pdo->prepare("UPDATE staff_schedule SET schedule_status='rejected',approved_by=NULL,approved_at=NULL WHERE id IN ($in) AND schedule_status='review'");
            $stmt->execute($ids);
            logAction('REJECT','staff_schedule',null,'Administrator returned selected schedules for HR revision.');
            $notice='Selected schedules were returned to HR for revision. No employee emails were sent.';
        } elseif ($action === 'publish_week') {
            if (!$canFinalize) throw new RuntimeException('You are not authorized to publish schedules.');
            $ids=array_values(array_filter(array_map('intval',$_POST['schedule_ids'] ?? [])));
            if (!$ids) throw new RuntimeException('Select approved schedules to publish.');
            $in=implode(',',array_fill(0,count($ids),'?'));
            $pdo->beginTransaction();
            $stmt=$pdo->prepare("SELECT sc.id,sc.staff_id,sc.work_date,sc.shift_start,sc.shift_end,sc.notes,CONCAT(s.first_name,' ',s.last_name) AS staff_name,
                (SELECT u2.email FROM users u2 WHERE u2.staff_id=sc.staff_id AND u2.status='active' AND u2.email IS NOT NULL AND u2.email<>'' ORDER BY u2.id LIMIT 1) AS email,
                (SELECT u3.full_name FROM users u3 WHERE u3.staff_id=sc.staff_id AND u3.status='active' AND u3.email IS NOT NULL AND u3.email<>'' ORDER BY u3.id LIMIT 1) AS full_name
                FROM staff_schedule sc JOIN staff s ON s.id=sc.staff_id
                LEFT JOIN users u ON u.staff_id=s.id AND u.status='active'
                WHERE sc.id IN ($in) AND sc.schedule_status='approved' FOR UPDATE");
            $stmt->execute($ids);
            $rows=$stmt->fetchAll();
            if (!$rows) throw new RuntimeException('No approved schedules were selected. Approve them before publishing.');
            $update=$pdo->prepare("UPDATE staff_schedule SET schedule_status='published',published_by=?,published_at=NOW(),email_status='pending' WHERE id=? AND schedule_status='approved'");
            foreach($rows as $r) $update->execute([(int)$user['id'],(int)$r['id']]);
            $pdo->commit();
            logAction('PUBLISH','staff_schedule',null,'Published '.count($rows).' staff schedule assignment(s).');
            // Email only after publication has committed. A successful send is recorded to prevent duplicates.
            $sent=0; $missing=0; $failed=0;
            foreach($rows as $r) {
                if (!filter_var((string)$r['email'],FILTER_VALIDATE_EMAIL)) {
                    $missing++;
                    $pdo->prepare("UPDATE staff_schedule SET email_status='no_email' WHERE id=?")->execute([(int)$r['id']]);
                    continue;
                }
                $dateLabel=date('F j, Y',strtotime($r['work_date']));
                $html='<p>Hello '.h($r['full_name'] ?: $r['staff_name']).',</p><p>Your BHIMS duty schedule has been finalized and published.</p><table cellpadding="8" cellspacing="0" border="1"><tr><th align="left">Date</th><td>'.h($dateLabel).'</td></tr><tr><th align="left">Shift</th><td>'.h(substr($r['shift_start'],0,5).' – '.substr($r['shift_end'],0,5)).'</td></tr><tr><th align="left">Notes</th><td>'.h($r['notes'] ?: 'No additional notes').'</td></tr></table><p>Please contact your supervisor if you have questions.</p><p>BHIMS · Barangay Health Information &amp; Management System</p>';
                $plain="Your BHIMS duty schedule has been finalized.\nDate: $dateLabel\nShift: ".substr($r['shift_start'],0,5)." - ".substr($r['shift_end'],0,5)."\nNotes: ".($r['notes'] ?: 'No additional notes');
                if (sendBhimsMail((string)$r['email'],(string)($r['full_name'] ?: $r['staff_name']),'Your finalized BHIMS duty schedule',$html,$plain)) {
                    $pdo->prepare("UPDATE staff_schedule SET email_status='sent',email_sent_at=NOW() WHERE id=? AND email_sent_at IS NULL")->execute([(int)$r['id']]);
                    $sent++;
                } else {
                    $pdo->prepare("UPDATE staff_schedule SET email_status='failed' WHERE id=? AND email_sent_at IS NULL")->execute([(int)$r['id']]);
                    $failed++;
                }
            }
            $notice="Schedule published. Email results: $sent sent, $missing missing email address, $failed failed. No duplicate emails are sent for already-notified entries.";
        } elseif ($action === 'save_requirement') {
            $date=$_POST['requirement_date'] ?? '';
            $position=trim($_POST['position'] ?? '');
            $required=max(0,min(100,(int)($_POST['required_count'] ?? 0)));
            if (!validDate($date) || $position==='') throw new RuntimeException('Choose a date and enter a position.');
            $stmt=$pdo->prepare("INSERT INTO staff_schedule_requirements (work_date,position,required_count,updated_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE required_count=VALUES(required_count),updated_by=VALUES(updated_by),updated_at=NOW()");
            $stmt->execute([$date,$position,$required,$user['id']]);
            logAction('UPDATE','staff_schedule_requirements',null,'Updated workforce coverage requirement.');
            $notice='Workforce requirement saved.';
        } elseif ($action === 'delete_draft') {
            $id=(int)($_POST['schedule_id'] ?? 0);
            $stmt=$pdo->prepare("DELETE FROM staff_schedule WHERE id=? AND schedule_status IN ('draft','review')");
            $stmt->execute([$id]);
            if (!$stmt->rowCount()) throw new RuntimeException('Only draft or review schedules can be removed.');
            logAction('DELETE','staff_schedule',$id,'Removed draft/review schedule.');
            $notice='Schedule removed.';
        }
    } catch(Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error=$e->getMessage();
    }
    if ($notice !== '') { redirectWeek($weekStartStr); }
}

$allStaff=$pdo->query("SELECT * FROM staff ORDER BY last_name,first_name")->fetchAll();
$staffList=$pdo->query("SELECT id,first_name,last_name,position,status FROM staff WHERE status='active' ORDER BY last_name,first_name")->fetchAll();
$sc=$pdo->prepare("SELECT sc.*,CONCAT(s.first_name,' ',s.last_name) AS staff_name,s.position
    FROM staff_schedule sc JOIN staff s ON s.id=sc.staff_id
    WHERE sc.work_date BETWEEN ? AND ? ORDER BY sc.work_date,sc.shift_start");
$sc->execute([$weekStartStr,$weekEndStr]);
$schedules=$sc->fetchAll();
$req=$pdo->prepare("SELECT * FROM staff_schedule_requirements WHERE work_date BETWEEN ? AND ? ORDER BY work_date,position");
$req->execute([$weekStartStr,$weekEndStr]);
$requirements=$req->fetchAll();
$positions=$pdo->query("SELECT DISTINCT position FROM staff WHERE status='active' AND position IS NOT NULL AND position<>'' ORDER BY position")->fetchAll(PDO::FETCH_COLUMN);
$days=[]; for($i=0;$i<7;$i++) $days[]=$weekStart->modify("+$i days");
$prev=$weekStart->modify('-7 days')->format('Y-m-d'); $next=$weekStart->modify('+7 days')->format('Y-m-d');
$conflictIds=[];
foreach($schedules as $a) foreach($schedules as $b) {
    if ((int)$a['id'] >= (int)$b['id'] || (int)$a['staff_id'] !== (int)$b['staff_id']) continue;
    $as=new DateTimeImmutable($a['work_date'].' '.$a['shift_start']); $ae=new DateTimeImmutable($a['work_date'].' '.$a['shift_end']); if($ae<=$as)$ae=$ae->modify('+1 day');
    $bs=new DateTimeImmutable($b['work_date'].' '.$b['shift_start']); $be=new DateTimeImmutable($b['work_date'].' '.$b['shift_end']); if($be<=$bs)$be=$be->modify('+1 day');
    if($as<$be && $ae>$bs){$conflictIds[(int)$a['id']]=true;$conflictIds[(int)$b['id']]=true;}
}
$counts=[];
foreach($schedules as $s) {
    $key=$s['work_date'].'|'.($s['position'] ?: 'Unassigned');
    if(!isset($counts[$key]))$counts[$key]=0;
    if($s['schedule_status']!=='cancelled')$counts[$key]++;
}
$csrf=csrfField();
require __DIR__ . '/../../../includes/header.php';
?>
<link rel="stylesheet" href="/css/staff-scheduler.css">
<section class="scheduler-page staff-directory">
  <div class="scheduler-heading"><div><p class="eyebrow">PEOPLE &amp; WORKFORCE</p><h1>Staff Management</h1><p class="muted">Maintain employee records and manage duty assignments in one workspace.</p></div></div>
  <section class="scheduler-panel">
    <div class="panel-heading"><div><h2>Add Staff Member</h2><p>Register a staff member before assigning duty schedules.</p></div></div>
    <form method="post" class="staff-add-form"><?=csrfField()?><input type="hidden" name="action" value="add_staff">
      <label>First name<input name="first_name" required maxlength="100"></label>
      <label>Last name<input name="last_name" required maxlength="100"></label>
      <label>Position<input name="position" placeholder="e.g. Midwife, BHW, Doctor"></label>
      <label>Contact<input name="contact_number"></label>
      <label>Hire date<input type="date" name="hire_date"></label>
      <label>Daily rate (₱)<input type="number" name="daily_rate" min="0" step="0.01"></label>
      <label class="staff-address">Address<input name="address"></label>
      <button class="btn btn-primary" type="submit">Add Staff</button>
    </form>
  </section>
  <section class="scheduler-panel">
    <div class="panel-heading"><div><h2>Staff Directory</h2><p><?=count($allStaff)?> registered staff member(s)</p></div></div>
    <div class="table-scroll"><table class="schedule-table"><thead><tr><th>ID</th><th>Name</th><th>Position</th><th>Contact</th><th>Daily rate</th><th>Status</th></tr></thead><tbody>
    <?php foreach($allStaff as $person): ?><tr><td>#<?= (int)$person['id']?></td><td><?=h($person['last_name'].', '.$person['first_name'])?></td><td><?=h($person['position'])?></td><td><?=h($person['contact_number'])?></td><td>₱<?=number_format((float)$person['daily_rate'],2)?></td><td><?=h($person['status'])?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </section>
</section>
<section class="scheduler-page">
  <div class="scheduler-heading">
    <div><p class="eyebrow">WORKFORCE OPERATIONS</p><h1>Staff &amp; Schedule</h1><p class="muted">Plan duty assignments, review coverage, and publish finalized schedules.</p></div>
    <div class="heading-actions"><button class="btn btn-light" type="button" onclick="window.print()">Print roster</button><button class="btn btn-primary" type="button" onclick="openScheduleModal()">＋ Create schedule</button></div>
  </div>
  <?php if($error): ?><div class="scheduler-alert alert-error"><?=h($error)?></div><?php endif; ?>
  <?php if($notice): ?><div class="scheduler-alert alert-success"><?=h($notice)?></div><?php endif; ?>
  <div class="scheduler-toolbar">
    <div class="week-navigation"><a class="btn btn-light" href="?week=<?=h($prev)?>">‹</a><a class="btn btn-light" href="?week=<?=h(date('Y-m-d'))?>">Today</a><a class="btn btn-light" href="?week=<?=h($next)?>">›</a><strong><?=h($weekStart->format('M j').' – '.$weekEnd->format('M j, Y'))?></strong></div>
    <span class="status-legend"><i class="draft-dot"></i> Draft <i class="review-dot"></i> For admin review <i class="approved-dot"></i> Approved <i class="rejected-dot"></i> Returned <i class="published-dot"></i> Published <i class="conflict-dot"></i> Overlap</span>
  </div>
  <div class="calendar-scroll"><div class="week-calendar">
    <div class="calendar-corner">STAFF / DAY</div>
    <?php foreach($days as $d): ?><div class="day-heading <?= $d->format('Y-m-d')===date('Y-m-d')?'is-today':'' ?>"><b><?=h($d->format('D'))?></b><span><?=h($d->format('M j'))?></span></div><?php endforeach; ?>
    <?php foreach($staffList as $staff): ?>
      <div class="staff-label"><b><?=h($staff['first_name'].' '.$staff['last_name'])?></b><span><?=h($staff['position'] ?: 'Staff')?></span></div>
      <?php foreach($days as $d): $date=$d->format('Y-m-d'); ?>
        <div class="calendar-cell" data-date="<?=h($date)?>" onclick="openScheduleModal(<?=json_encode($date)?>,<?= (int)$staff['id']?>)">
          <?php foreach($schedules as $s): if((int)$s['staff_id']!==(int)$staff['id'] || $s['work_date']!==$date)continue; ?>
            <button type="button" class="shift-note status-<?=h($s['schedule_status'])?> <?=isset($conflictIds[(int)$s['id']])?'has-conflict':''?>" onclick="event.stopPropagation();showScheduleDetails(<?= (int)$s['id']?>)" title="View schedule details">
              <strong><?=h(substr($s['shift_start'],0,5).'–'.substr($s['shift_end'],0,5))?></strong><span><?=h($s['notes'] ?: $s['schedule_status'])?></span>
              <?php if(isset($conflictIds[(int)$s['id']])): ?><em>Overlap</em><?php endif; ?>
            </button>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if(!$staffList): ?><div class="calendar-empty">No active staff members found. Add staff members to begin scheduling.</div><?php endif; ?>
  </div></div>
  <div class="scheduler-stats">
    <article><span>Assignments this week</span><b><?=count($schedules)?></b></article>
    <article><span>Needs review</span><b><?=count(array_filter($schedules,fn($s)=>$s['schedule_status']==='review'))?></b></article>
    <article><span>Approved</span><b><?=count(array_filter($schedules,fn($s)=>$s['schedule_status']==='approved'))?></b></article>
    <article><span>Overlapping assignments</span><b class="<?=count($conflictIds)?'text-danger':''?>"><?=count($conflictIds)?></b></article>
  </div>
  <section class="scheduler-panel">
    <div class="panel-heading"><div><h2>Workforce coverage</h2><p>Set the minimum number of staff needed for each position and day.</p></div></div>
    <form method="post" class="coverage-form"><?= $csrf ?><input type="hidden" name="action" value="save_requirement"><input type="hidden" name="week" value="<?=h($weekStartStr)?>">
      <label>Date<select name="requirement_date" required><?php foreach($days as $d): ?><option value="<?=h($d->format('Y-m-d'))?>"><?=h($d->format('D, M j'))?></option><?php endforeach; ?></select></label>
      <label>Position<select name="position" required><?php foreach($positions as $p): ?><option value="<?=h($p)?>"><?=h($p)?></option><?php endforeach; ?></select></label>
      <label>Minimum staff<input type="number" name="required_count" min="0" max="100" value="1" required></label>
      <button class="btn btn-light" type="submit">Save requirement</button>
    </form>
    <div class="coverage-list">
      <?php if(!$requirements): ?><p class="muted">No staffing targets configured for this week. Add requirements above to monitor coverage.</p><?php endif; ?>
      <?php foreach($requirements as $r): $assigned=$counts[$r['work_date'].'|'.$r['position']]??0; $short=max(0,(int)$r['required_count']-$assigned); ?>
        <div class="coverage-row"><div><b><?=h(date('D, M j',strtotime($r['work_date'])))?> · <?=h($r['position'])?></b><span><?= $assigned ?> assigned / <?= (int)$r['required_count'] ?> required</span></div><span class="coverage-state <?= $short?'coverage-short':'coverage-ok' ?>"><?= $short ? $short.' more needed' : 'Covered' ?></span></div>
      <?php endforeach; ?>
    </div>
  </section>
  <section class="scheduler-panel">
    <div class="panel-heading"><div><h2>Schedule review &amp; publication</h2><p>Review assignments before approval. Email is sent only after publication.</p></div></div>
    <form method="post" id="reviewForm"><?= $csrf ?><input type="hidden" name="week" value="<?=h($weekStartStr)?>">
      <div class="table-scroll"><table class="schedule-table"><thead><tr><th><input type="checkbox" id="selectAll" aria-label="Select all"></th><th>Date</th><th>Employee</th><th>Position</th><th>Shift</th><th>Status</th><th>Email</th><th>Action</th></tr></thead><tbody>
      <?php foreach($schedules as $s): ?><tr><td><input type="checkbox" name="schedule_ids[]" value="<?= (int)$s['id']?>" class="row-select"></td><td><?=h(date('M j, Y',strtotime($s['work_date'])))?></td><td><?=h($s['staff_name'])?></td><td><?=h($s['position'])?></td><td><?=h(substr($s['shift_start'],0,5).' – '.substr($s['shift_end'],0,5))?></td><td><span class="schedule-status status-<?=h($s['schedule_status'])?>"><?=h(str_replace('_',' ',$s['schedule_status']))?></span><?php if(isset($conflictIds[(int)$s['id']])): ?><span class="inline-warning">Overlap</span><?php endif; ?></td><td><?=h($s['email_status'] ?? 'not_sent')?></td><td><?php if(in_array($s['schedule_status'],['draft','review'],true)): ?><button class="link-button" type="button" onclick="editSchedule(<?= (int)$s['id']?>)">Edit</button><?php endif; ?><?php if(in_array($s['schedule_status'],['draft','review'],true)): ?><button class="link-button danger-link" type="submit" form="delete-<?= (int)$s['id']?>">Remove</button><?php endif; ?></td></tr><?php endforeach; ?>
      <?php if(!$schedules): ?><tr><td colspan="8" class="empty-cell">No schedule assignments for this week.</td></tr><?php endif; ?>
      </tbody></table></div>
      <div class="review-actions">
        <?php if(($user['role'] ?? '') === 'hr'): ?>
          <button class="btn btn-light" name="action" value="submit_review">Submit selected to admin</button>
        <?php endif; ?>
        <?php if(($user['role'] ?? '') === 'admin'): ?>
          <button class="btn btn-primary" name="action" value="approve_week">Approve selected</button>
          <button class="btn btn-light" name="action" value="reject_week" onclick="return confirm('Return selected schedules to HR for revision?')">Reject / return to HR</button>
          <button class="btn btn-publish" name="action" value="publish_week" onclick="return confirm('Publish the selected approved schedules and email assigned employees?')">Finalize &amp; publish selected</button>
        <?php endif; ?>
      </div>
    </form>
    <?php foreach($schedules as $s): if(in_array($s['schedule_status'],['draft','review'],true)): ?><form method="post" id="delete-<?= (int)$s['id']?>" class="hidden-form"><?= $csrf ?><input type="hidden" name="action" value="delete_draft"><input type="hidden" name="schedule_id" value="<?= (int)$s['id']?>"><input type="hidden" name="week" value="<?=h($weekStartStr)?>"></form><?php endif; endforeach; ?>
  </section>
</section>
<div class="schedule-modal-backdrop" id="scheduleModal" aria-hidden="true"><div class="schedule-modal" role="dialog" aria-modal="true" aria-labelledby="scheduleModalTitle">
  <div class="modal-top"><div><p class="eyebrow">WORKFORCE ASSIGNMENT</p><h2 id="scheduleModalTitle">Create schedule</h2></div><button type="button" class="modal-close" onclick="closeScheduleModal()" aria-label="Close">×</button></div>
  <form method="post"><?= $csrf ?><input type="hidden" name="action" value="save_schedule"><input type="hidden" name="schedule_id" id="scheduleId" value=""><input type="hidden" name="week" value="<?=h($weekStartStr)?>">
    <label>Employee<select name="staff_id" id="modalStaff" required><?php foreach($staffList as $s): ?><option value="<?= (int)$s['id']?>"><?=h($s['first_name'].' '.$s['last_name'].' · '.$s['position'])?></option><?php endforeach; ?></select></label>
    <div class="modal-grid"><label>Work date<input type="date" name="work_date" id="modalDate" required></label><label>Shift start<input type="time" name="shift_start" id="modalStart" required></label><label>Shift end<input type="time" name="shift_end" id="modalEnd" required></label></div>
    <label>Sticky note / assignment details<textarea name="notes" id="modalNotes" rows="3" maxlength="255" placeholder="e.g. Immunization desk, morning triage, community outreach"></textarea></label>
    <p class="modal-hint">BHIMS checks overlapping assignments before saving. New assignments are saved as drafts; no email is sent.</p>
    <div class="modal-actions"><button type="button" class="btn btn-light" onclick="closeScheduleModal()">Cancel</button><button type="submit" class="btn btn-primary">Save draft</button></div>
  </form>
</div></div>
<script>
const scheduleData = <?=json_encode(array_map(fn($s)=>['id'=>(int)$s['id'],'staff_id'=>(int)$s['staff_id'],'date'=>$s['work_date'],'start'=>substr($s['shift_start'],0,5),'end'=>substr($s['shift_end'],0,5),'notes'=>$s['notes']],$schedules),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
function openScheduleModal(date='',staffId=''){document.getElementById('scheduleId').value='';document.getElementById('scheduleModalTitle').textContent='Create schedule';if(date)document.getElementById('modalDate').value=date;if(staffId)document.getElementById('modalStaff').value=staffId;document.getElementById('modalStart').value='08:00';document.getElementById('modalEnd').value='17:00';document.getElementById('modalNotes').value='';document.getElementById('scheduleModal').classList.add('is-open');}
function closeScheduleModal(){document.getElementById('scheduleModal').classList.remove('is-open');}
function editSchedule(id){const s=scheduleData.find(x=>x.id===id);if(!s)return;openScheduleModal(s.date,s.staff_id);document.getElementById('scheduleId').value=s.id;document.getElementById('scheduleModalTitle').textContent='Edit draft schedule';document.getElementById('modalStart').value=s.start;document.getElementById('modalEnd').value=s.end;document.getElementById('modalNotes').value=s.notes||'';}
function showScheduleDetails(id){const s=scheduleData.find(x=>x.id===id);if(!s)return;alert('Schedule details\\nDate: '+s.date+'\\nTime: '+s.start+'–'+s.end+'\\nNotes: '+(s.notes||'None'));}
document.getElementById('scheduleModal').addEventListener('click',e=>{if(e.target.id==='scheduleModal')closeScheduleModal();});
document.getElementById('selectAll').addEventListener('change',e=>document.querySelectorAll('.row-select').forEach(c=>c.checked=e.target.checked));
</script>
<?php require __DIR__ . '/../../../includes/footer.php'; ?>
