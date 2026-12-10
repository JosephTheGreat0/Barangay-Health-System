<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../includes/auth.php';
requireModule('financial');
$pdo=getDB(); $user=currentUser();
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT)?:0;
$st=$pdo->prepare("SELECT requested_by,receipt_path,receipt_original_name FROM financial_expense_requests WHERE id=?");
$st->execute([$id]); $r=$st->fetch();
if(!$r || !$r['receipt_path'] || (($user['role']??'')!=='admin' && (int)$r['requested_by']!==(int)$user['id'])) {
 http_response_code(404); exit('Receipt not found.');
}
$base=dirname(__DIR__,3).'/storage/financial_receipts/';
$file=$base.basename($r['receipt_path']);
if(!is_file($file)){http_response_code(404);exit('Receipt file is unavailable.');}
$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);
if(!in_array($mime,['image/jpeg','image/png','application/pdf'],true)){http_response_code(415);exit('Unsupported receipt file.');}
header('Content-Type: '.$mime);
header('Content-Length: '.(string)filesize($file));
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="receipt-'.$id.'.'.($mime==='application/pdf'?'pdf':($mime==='image/png'?'png':'jpg')).'"');
readfile($file);
