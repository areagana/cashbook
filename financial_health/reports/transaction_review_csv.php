<?php
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/transaction_review.php';
$from=fhDate($_GET['from']??date('Y-m-01'));
$to=fhDate($_GET['to']??date('Y-m-d'));
if($from>$to) { http_response_code(400);exit('Invalid date range'); }
$rows=khFhTransactionReview($bookId,$from,$to,1000);
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="KashHub_Transaction_Review_'.$from.'_to_'.$to.'.csv"');
$out=fopen('php://output','w');
fputcsv($out,['Transaction ID','Date','Type','Details','Cash in','Cash out','Proposed accounting','Reason','Linked journal','Journal status']);
foreach($rows as $r) {
    $safe=static function($value) { $v=(string)$value; return preg_match('/^[=+@\-\t\r]/',$v)?"'".$v:$v; };
    fputcsv($out,[(int)$r['id'],$safe($r['created_at']),$safe($r['type']),$safe($r['details']),$r['cash_in'],$r['cash_out'],$safe($r['suggested_classification']),$safe($r['explanation']),(int)$r['journal_entry_id'],$safe($r['journal_status']??'')]);
}
fclose($out);
