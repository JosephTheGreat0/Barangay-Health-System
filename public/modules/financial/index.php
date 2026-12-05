<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/audit.php';
requireModule('financial');

$pdo = getDB();
$user = currentUser();
$isAdmin = ($user['role'] ?? '') === 'admin';
$msg = '';
$error = '';
function fin_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function fin_money($v): string { return '₱' . number_format((float)$v, 2); }
function fin_redirect(): never { header('Location: /modules/financial/index.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'donation') {
            $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $category = trim((string)($_POST['category'] ?? 'Donation'));
            $date = (string)($_POST['transaction_date'] ?? '');
            $description = trim((string)($_POST['description'] ?? ''));
            if ($amount === false || $amount <= 0 || $category === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new RuntimeException('Enter a valid donation amount, category and date.');
            }
            $st = $pdo->prepare("INSERT INTO financial_transactions (txn_type,category,amount,description,transaction_date,recorded_by) VALUES ('income',?,?,?,?,?)");
            $st->execute([$category, $amount, substr($description,0,255), $date, $user['id']]);
            logAction('CREATE','financial',$pdo->lastInsertId(),'Recorded donation contribution.');
            fin_redirect();
        }
        if ($action === 'budget' && $isAdmin) {
            $amount = filter_var($_POST['allocated_amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $start = (string)($_POST['period_start'] ?? '');
            $end = (string)($_POST['period_end'] ?? '');
            $name = trim((string)($_POST['budget_name'] ?? ''));
            $category = trim((string)($_POST['category'] ?? ''));
            if ($amount === false || $amount <= 0 || $name === '' || $category === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$end) || $end < $start) {
                throw new RuntimeException('Complete the budget details with a valid amount and date range.');
            }
            $funds=(float)$pdo->query("SELECT COALESCE(SUM(CASE WHEN txn_type='income' THEN amount ELSE -amount END),0) FROM financial_transactions")->fetchColumn();
            $allocated=(float)$pdo->query("SELECT COALESCE(SUM(GREATEST(b.allocated_amount-COALESCE((SELECT SUM(CASE WHEN r.status='verified' THEN COALESCE(r.actual_amount,r.requested_amount) ELSE r.requested_amount END) FROM financial_expense_requests r WHERE r.budget_id=b.id AND r.status IN ('submitted','approved','receipt_submitted','verified')),0),0)),0) FROM financial_budgets b WHERE b.status='active'")->fetchColumn();
            if ($amount > $funds-$allocated+0.009) throw new RuntimeException('This allocation exceeds unallocated available funds. Record confirmed donations or reduce existing allocations first.');
            $st=$pdo->prepare("INSERT INTO financial_budgets (budget_name,category,allocated_amount,period_start,period_end,notes,created_by) VALUES (?,?,?,?,?,?,?)");
            $st->execute([$name,$category,$amount,$start,$end,substr(trim((string)($_POST['notes']??'')),0,500),$user['id']]);
            logAction('CREATE','financial_budget',(int)$pdo->lastInsertId(),'Created budget allocation.');
            fin_redirect();
        }
        if ($action === 'request') {
            $budgetId=(int)($_POST['budget_id']??0);
            $qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_FLOAT);
            $unit=filter_var($_POST['estimated_unit_cost']??null,FILTER_VALIDATE_FLOAT);
            $item=trim((string)($_POST['item_description']??''));
            $purpose=trim((string)($_POST['purpose']??''));
            $vendor=trim((string)($_POST['vendor_name']??''));
            if ($budgetId<1 || $qty===false || $qty<=0 || $unit===false || $unit<=0 || $item==='' || $purpose==='') throw new RuntimeException('Complete all required request details.');
            $pdo->beginTransaction();
            $b=$pdo->prepare("SELECT * FROM financial_budgets WHERE id=? AND status='active' AND CURDATE() BETWEEN period_start AND period_end FOR UPDATE");
            $b->execute([$budgetId]); $budget=$b->fetch();
            if (!$budget) throw new RuntimeException('The selected budget is not active for today.');
            $used=$pdo->prepare("SELECT COALESCE(SUM(CASE WHEN status IN ('submitted','approved','receipt_submitted') THEN requested_amount WHEN status='verified' THEN COALESCE(actual_amount,requested_amount) ELSE 0 END),0) FROM financial_expense_requests WHERE budget_id=?");
            $used->execute([$budgetId]); $reserved=(float)$used->fetchColumn();
            $requested=round((float)$qty*(float)$unit,2);
            if ($requested > (float)$budget['allocated_amount']-$reserved) throw new RuntimeException('This request exceeds the remaining budget allocation.');
            $st=$pdo->prepare("INSERT INTO financial_expense_requests (budget_id,requested_by,item_description,vendor_name,purpose,quantity,estimated_unit_cost,requested_amount) VALUES (?,?,?,?,?,?,?,?)");
            $st->execute([$budgetId,$user['id'],$item,substr($vendor,0,150),$purpose,$qty,$unit,$requested]);
            $id=(int)$pdo->lastInsertId();
            logAction('SUBMIT','financial_request',$id,'Submitted expense request for approval.');
            $pdo->commit(); fin_redirect();
        }
        if ($action === 'decision' && $isAdmin) {
            $id=(int)($_POST['request_id']??0);
            $decision=(string)($_POST['decision']??'');
            $note=substr(trim((string)($_POST['decision_note']??'')),0,500);
            if ($id<1 || !in_array($decision,['approved','rejected'],true)) throw new RuntimeException('Invalid approval decision.');
            $pdo->beginTransaction();
            $st=$pdo->prepare("SELECT * FROM financial_expense_requests WHERE id=? FOR UPDATE");
            $st->execute([$id]); $req=$st->fetch();
            if (!$req || $req['status']!=='submitted') throw new RuntimeException('This request has already been processed.');
            if ((int)$req['requested_by']===(int)$user['id']) throw new RuntimeException('You cannot approve or reject an expense request that you submitted.');
            if ($decision==='approved') {
                $b=$pdo->prepare("SELECT * FROM financial_budgets WHERE id=? AND status='active' FOR UPDATE");
                $b->execute([$req['budget_id']]); $budget=$b->fetch();
                $used=$pdo->prepare("SELECT COALESCE(SUM(requested_amount),0) FROM financial_expense_requests WHERE budget_id=? AND status IN ('submitted','approved','receipt_submitted','verified') AND id<>?");
                $used->execute([$req['budget_id'],$id]); $reserved=(float)$used->fetchColumn();
                if (!$budget || (float)$req['requested_amount']>(float)$budget['allocated_amount']-$reserved) throw new RuntimeException('Insufficient remaining budget. The request cannot be approved.');
            }
            $up=$pdo->prepare("UPDATE financial_expense_requests SET status=?,admin_decision_by=?,admin_decision_at=NOW(),decision_note=? WHERE id=? AND status='submitted'");
            $up->execute([$decision,$user['id'],$note,$id]);
            logAction('DECISION','financial_request',$id,'Administrator '.$decision.' expense request.');
            $pdo->commit(); fin_redirect();
        }
        if ($action === 'liquidate') {
            $id=(int)($_POST['request_id']??0);
            $actual=filter_var($_POST['actual_amount']??null,FILTER_VALIDATE_FLOAT);
            if ($id<1 || $actual===false || $actual<=0 || empty($_FILES['receipt']['tmp_name'])) throw new RuntimeException('Upload a receipt and enter the actual amount paid.');
            $pdo->beginTransaction();
            $st=$pdo->prepare("SELECT * FROM financial_expense_requests WHERE id=? FOR UPDATE");
            $st->execute([$id]); $req=$st->fetch();
            if (!$req || (int)$req['requested_by']!==(int)$user['id'] || $req['status']!=='approved') throw new RuntimeException('Only the requester can liquidate an approved request.');
            if ((float)$actual > (float)$req['requested_amount'] + 0.009) throw new RuntimeException('Actual expense cannot exceed the approved amount. Submit a new request for additional funds.');
            $file=$_FILES['receipt'];
            if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || (int)$file['size']>5*1024*1024) throw new RuntimeException('Receipt upload failed or exceeds 5 MB.');
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $ext=['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'][$mime]??null;
            if (!$ext) throw new RuntimeException('Receipt must be JPG, PNG or PDF.');
            $dir=dirname(__DIR__,3).'/storage/financial_receipts';
            if (!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('Receipt storage is unavailable.');
            $stored=bin2hex(random_bytes(24)).'.'.$ext;
            if (!move_uploaded_file($file['tmp_name'],$dir.'/'.$stored)) throw new RuntimeException('Could not securely save the receipt.');
            $up=$pdo->prepare("UPDATE financial_expense_requests SET status='receipt_submitted',receipt_path=?,receipt_original_name=?,actual_amount=?,liquidated_by=?,liquidated_at=NOW() WHERE id=?");
            $up->execute([$stored,substr(basename((string)$file['name']),0,180),$actual,$user['id'],$id]);
            logAction('LIQUIDATE','financial_request',$id,'Submitted expense liquidation and receipt.');
            $pdo->commit(); fin_redirect();
        }
        if ($action === 'verify' && $isAdmin) {
            $id=(int)($_POST['request_id']??0);
            $pdo->beginTransaction();
            $st=$pdo->prepare("SELECT * FROM financial_expense_requests WHERE id=? FOR UPDATE");
            $st->execute([$id]); $req=$st->fetch();
            if (!$req || $req['status']!=='receipt_submitted' || !$req['receipt_path']) throw new RuntimeException('This request is not ready for verification.');
            $ins=$pdo->prepare("INSERT INTO financial_transactions (txn_type,category,amount,description,reference_module,reference_id,transaction_date,recorded_by) VALUES ('expense','Approved Purchase',?,?,'expense_request',?,CURDATE(),?)");
            $ins->execute([$req['actual_amount'],'Verified purchase: '.$req['item_description'].' (request #'.$id.')',$id,$user['id']]);
            $ledger=(int)$pdo->lastInsertId();
            $up=$pdo->prepare("UPDATE financial_expense_requests SET status='verified',verified_by=?,verified_at=NOW(),ledger_transaction_id=? WHERE id=? AND status='receipt_submitted'");
            $up->execute([$user['id'],$ledger,$id]);
            logAction('VERIFY','financial_request',$id,'Verified receipt and posted expense to ledger.');
            $pdo->commit(); fin_redirect();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error=$e instanceof RuntimeException ? $e->getMessage() : 'The operation could not be completed. Check the details and try again.';
        error_log('BHIMS financial workflow error: '.$e->getMessage());
    }
}

$donations=(float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE txn_type='income'")->fetchColumn();
$expenses=(float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM financial_transactions WHERE txn_type='expense'")->fetchColumn();
$balance=$donations-$expenses;
$budgets=$pdo->query("SELECT b.*, COALESCE((SELECT SUM(CASE WHEN r.status='verified' THEN COALESCE(r.actual_amount,r.requested_amount) ELSE r.requested_amount END) FROM financial_expense_requests r WHERE r.budget_id=b.id AND r.status IN ('submitted','approved','receipt_submitted','verified')),0) reserved FROM financial_budgets b ORDER BY b.created_at DESC")->fetchAll();
$activeBudgets=array_values(array_filter($budgets,fn($b)=>$b['status']==='active' && $b['period_start']<=date('Y-m-d') && $b['period_end']>=date('Y-m-d')));
$sql="SELECT r.*,b.budget_name,b.category budget_category,u.full_name requester,a.full_name approver FROM financial_expense_requests r JOIN financial_budgets b ON b.id=r.budget_id JOIN users u ON u.id=r.requested_by LEFT JOIN users a ON a.id=r.admin_decision_by ORDER BY FIELD(r.status,'submitted','receipt_submitted','approved','rejected','verified','cancelled'),r.created_at DESC LIMIT 100";
$requests=$pdo->query($sql)->fetchAll();
$transactions=$pdo->query("SELECT ft.*,u.full_name recorded_by_name FROM financial_transactions ft LEFT JOIN users u ON u.id=ft.recorded_by ORDER BY ft.transaction_date DESC,ft.id DESC LIMIT 50")->fetchAll();
$pageTitle='Financial Management';
require __DIR__.'/../../../includes/header.php';
?>
<link rel="stylesheet" href="/css/financial-controls.css">
<section class="fin-heading">
 <div><p class="fin-eyebrow">FINANCE &amp; ACCOUNTABILITY</p><h1>Financial Management</h1><p>Track donations, control budget allocations, approve requests and verify every purchase.</p></div>
 <span class="fin-secure">● Controlled workflow</span>
</section>
<?php if($error): ?><div class="fin-alert fin-error"><?=fin_h($error)?></div><?php endif; ?>
<div class="fin-stats">
 <article><span>Total Donations</span><strong><?=fin_money($donations)?></strong><small>Recorded contributions and funding</small></article>
 <article><span>Verified Expenses</span><strong><?=fin_money($expenses)?></strong><small>Includes approved payroll and inventory postings</small></article>
 <article><span>Available Fund Balance</span><strong><?=fin_money($balance)?></strong><small>Donations less recorded expenses</small></article>
 <article><span>Pending Decisions</span><strong><?= (int)$pdo->query("SELECT COUNT(*) FROM financial_expense_requests WHERE status='submitted'")->fetchColumn() ?></strong><small>Awaiting administrator review</small></article>
</div>
<div class="fin-grid">
 <section class="fin-panel">
  <div class="fin-panel-head"><div><span class="fin-kicker">CONTRIBUTIONS</span><h2>Record a Donation</h2></div><span class="fin-icon">＋</span></div>
  <p class="fin-help">Record LGU funding, community donations or other contributions. This is not a sales or income-entry form.</p>
  <form method="post" class="fin-form">
   <?=csrfField()?><input type="hidden" name="action" value="donation">
   <label>Donation source / category<input name="category" required maxlength="100" placeholder="e.g. LGU funding, private donation"></label>
   <div class="fin-fields"><label>Amount (₱)<input type="number" name="amount" min="0.01" step="0.01" required></label><label>Date received<input type="date" name="transaction_date" value="<?=date('Y-m-d')?>" required></label></div>
   <label>Reference or notes<input name="description" maxlength="255" placeholder="Acknowledgment or reference number"></label>
   <button class="fin-primary">Record Donation</button>
  </form>
 </section>
 <?php if($isAdmin): ?>
 <section class="fin-panel">
  <div class="fin-panel-head"><div><span class="fin-kicker">SPENDING CONTROL</span><h2>Create Budget Allocation</h2></div><span class="fin-icon">₱</span></div>
  <p class="fin-help">Set an approved spending limit and coverage period before staff can request purchases.</p>
  <form method="post" class="fin-form">
   <?=csrfField()?><input type="hidden" name="action" value="budget">
   <label>Budget name<input name="budget_name" required maxlength="120" placeholder="e.g. Office and Utility Supplies"></label>
   <label>Budget category<input name="category" required maxlength="100" placeholder="e.g. Utilities, Medical Supplies"></label>
   <label>Allocated amount (₱)<input type="number" name="allocated_amount" min="0.01" step="0.01" required></label>
   <div class="fin-fields"><label>Start date<input type="date" name="period_start" required></label><label>End date<input type="date" name="period_end" required></label></div>
   <label>Notes<input name="notes" maxlength="500"></label>
   <button class="fin-primary">Save Budget Allocation</button>
  </form>
 </section>
 <?php endif; ?>
</div>
<section class="fin-panel">
 <div class="fin-panel-head"><div><span class="fin-kicker">REQUEST BEFORE PURCHASE</span><h2>Submit an Expense Request</h2></div><span class="fin-status">Approval required</span></div>
 <p class="fin-help">Do not purchase first. Submit the item, purpose and estimated cost. An administrator must approve it before the purchase is made.</p>
 <form method="post" class="fin-form">
  <?=csrfField()?><input type="hidden" name="action" value="request">
  <div class="fin-fields"><label>Budget allocation<select name="budget_id" required><option value="">Select an active budget</option><?php foreach($activeBudgets as $b):?><option value="<?=(int)$b['id']?>"><?=fin_h($b['budget_name'])?> — remaining <?=fin_money(max(0,(float)$b['allocated_amount']-(float)$b['reserved']))?></option><?php endforeach;?></select></label><label>Item / service<input name="item_description" required maxlength="180" placeholder="e.g. Drinking water, 5-gallon containers"></label></div>
  <div class="fin-fields"><label>Vendor / supplier (optional)<input name="vendor_name" maxlength="150"></label><label>Quantity<input type="number" name="quantity" min="0.01" step="0.01" value="1" required></label><label>Estimated unit cost (₱)<input type="number" name="estimated_unit_cost" min="0.01" step="0.01" required></label></div>
  <label>Purpose and justification<textarea name="purpose" rows="3" required placeholder="Explain why this purchase is necessary"></textarea></label>
  <button class="fin-primary" <?=count($activeBudgets)===0?'disabled':''?>>Submit for Admin Approval</button>
  <?php if(count($activeBudgets)===0):?><small class="fin-warning">No active budget is currently available. Ask an administrator to create an allocation.</small><?php endif;?>
 </form>
</section>
<section class="fin-panel">
 <div class="fin-panel-head"><div><span class="fin-kicker">BUDGET MONITORING</span><h2>Budget Allocations</h2></div></div>
 <div class="fin-table-wrap"><table class="fin-table"><thead><tr><th>Budget</th><th>Category</th><th>Allocated</th><th>Reserved / Used</th><th>Remaining</th><th>Coverage</th><th>Status</th></tr></thead><tbody>
 <?php foreach($budgets as $b):$remaining=max(0,(float)$b['allocated_amount']-(float)$b['reserved']);?><tr><td><strong><?=fin_h($b['budget_name'])?></strong></td><td><?=fin_h($b['category'])?></td><td><?=fin_money($b['allocated_amount'])?></td><td><?=fin_money($b['reserved'])?></td><td><?=fin_money($remaining)?></td><td><?=fin_h($b['period_start'])?> – <?=fin_h($b['period_end'])?></td><td><span class="fin-pill <?= $b['status']==='active'?'pill-green':'pill-muted'?>"><?=fin_h($b['status'])?></span></td></tr><?php endforeach;?>
 <?php if(!$budgets):?><tr><td colspan="7" class="fin-empty">No budget allocations have been created yet.</td></tr><?php endif;?>
 </tbody></table></div>
</section>
<section class="fin-panel">
 <div class="fin-panel-head"><div><span class="fin-kicker">REVIEW &amp; LIQUIDATION</span><h2>Expense Request Register</h2></div></div>
 <div class="fin-table-wrap"><table class="fin-table"><thead><tr><th>Request</th><th>Requested by</th><th>Budget</th><th>Requested</th><th>Status</th><th>Evidence / Action</th></tr></thead><tbody>
 <?php foreach($requests as $r):?><tr><td><strong>#<?=(int)$r['id']?> · <?=fin_h($r['item_description'])?></strong><small class="fin-sub"><?=fin_h($r['purpose'])?></small></td><td><?=fin_h($r['requester'])?></td><td><?=fin_h($r['budget_name'])?></td><td><?=fin_money($r['requested_amount'])?><?php if($r['actual_amount']!==null):?><small class="fin-sub">Actual: <?=fin_money($r['actual_amount'])?></small><?php endif;?></td><td><span class="fin-pill pill-<?=fin_h($r['status'])?>"><?=fin_h(str_replace('_',' ',$r['status']))?></span><?php if($r['decision_note']):?><small class="fin-sub"><?=fin_h($r['decision_note'])?></small><?php endif;?></td><td>
 <?php if($isAdmin && $r['status']==='submitted'):?>
 <form method="post" class="fin-action"><?=csrfField()?><input type="hidden" name="action" value="decision"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><input name="decision_note" placeholder="Decision note"><button name="decision" value="approved" class="fin-mini">Approve</button><button name="decision" value="rejected" class="fin-mini fin-danger">Reject</button></form>
 <?php elseif((int)$r['requested_by']===(int)$user['id'] && $r['status']==='approved'):?>
 <form method="post" enctype="multipart/form-data" class="fin-liquidate"><?=csrfField()?><input type="hidden" name="action" value="liquidate"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><label>Actual paid (₱)<input type="number" name="actual_amount" min="0.01" max="<?=fin_h($r['requested_amount'])?>" step="0.01" required></label><label>Receipt / proof (JPG, PNG, PDF; max 5 MB)<input type="file" name="receipt" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" required></label><button class="fin-mini">Submit Receipt</button></form>
 <?php elseif($isAdmin && $r['status']==='receipt_submitted'):?>
 <a class="fin-receipt" href="/modules/financial/receipt.php?id=<?=(int)$r['id']?>" target="_blank" rel="noopener">View receipt</a><form method="post" class="fin-action"><?=csrfField()?><input type="hidden" name="action" value="verify"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><button class="fin-mini">Verify &amp; Post Expense</button></form>
 <?php elseif($r['status']==='verified'):?><span class="fin-sub">Receipt verified · ledger #<?= (int)$r['ledger_transaction_id']?></span>
 <?php elseif($r['status']==='receipt_submitted'):?><span class="fin-sub">Receipt submitted for admin verification</span>
 <?php else:?><span class="fin-sub">No action required</span><?php endif;?>
 </td></tr><?php endforeach;?>
 <?php if(!$requests):?><tr><td colspan="6" class="fin-empty">No expense requests yet.</td></tr><?php endif;?>
 </tbody></table></div>
</section>
<section class="fin-panel">
 <div class="fin-panel-head"><div><span class="fin-kicker">FINANCIAL LEDGER</span><h2>Recent Transactions</h2></div></div>
 <div class="fin-table-wrap"><table class="fin-table"><thead><tr><th>Date</th><th>Type</th><th>Category</th><th>Amount</th><th>Description</th><th>Source</th><th>Recorded by</th></tr></thead><tbody>
 <?php foreach($transactions as $t):?><tr><td><?=fin_h($t['transaction_date'])?></td><td><span class="fin-pill <?=$t['txn_type']==='income'?'pill-green':'pill-muted'?>"><?= $t['txn_type']==='income'?'Donation':'Expense'?></span></td><td><?=fin_h($t['category'])?></td><td><?=fin_money($t['amount'])?></td><td><?=fin_h($t['description'])?></td><td><?=fin_h($t['reference_module']?:'manual')?></td><td><?=fin_h($t['recorded_by_name']??'System')?></td></tr><?php endforeach;?>
 <?php if(!$transactions):?><tr><td colspan="7" class="fin-empty">No transactions recorded.</td></tr><?php endif;?>
 </tbody></table></div>
</section>
<?php require __DIR__.'/../../../includes/footer.php'; ?>
