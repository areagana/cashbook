<?php
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/balance_sheet.php';
$date=(string)request('as_of','');
$dates=khFhDates($bookId);
if (!in_array($date,$dates,true)) { http_response_code(400); exit('Invalid snapshot date'); }
$report=khFhSnapshot($bookId,$date);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="KashHub_Balance_Sheet_'.$date.'.csv"');
header('Cache-Control: no-store');
$f=fopen('php://output','w');
function fhCsvCell($v): string {
 $s=(string)$v;
 return preg_match('/^[\s]*[=+\-@]/u',$s)?"'".$s:$s;
}
fputcsv($f,['KashHub Financial Health - Opening Snapshot (DRAFT)']);
fputcsv($f,['Book',fhCsvCell($book->name),'Date',$date,'Currency','UGX']);
fputcsv($f,['Group','Account','Description','Verification','Evidence','Amount (UGX)']);
foreach($report['lines'] as $line) fputcsv($f,[
 $line['kind'],fhCsvCell($line['label']),fhCsvCell($line['description']),
 $line['verification'],fhCsvCell($line['reference']),number_format($line['amount'],2,'.','')
]);
foreach($report['totals'] as $kind=>$amount) fputcsv($f,['Total '.$kind,'','','','',number_format($amount,2,'.','')]);
fputcsv($f,['Unexplained difference','','','','',number_format($report['gap'],2,'.','')]);
fputcsv($f,['Draft: opening snapshot only; not automatically reconciled with current cashbook movements']);
// Supporting schedules: NOT part of statement totals.
fputcsv($f,['']);
fputcsv($f,['SUPPORTING REGISTERS - EXCLUDED FROM OPENING BALANCE TOTALS']);
fputcsv($f,['Asset','Acquired','Net value (UGX)']);
$r=prepared_statements('SELECT name,acquired_on,purchase_cost,accumulated_depreciation FROM cashbook_financial_assets WHERE book_id=? AND (acquired_on IS NULL OR acquired_on<=?) ORDER BY name','is',[$bookId,$date]);
while($x=$r->fetch_assoc())fputcsv($f,[fhCsvCell($x['name']),$x['acquired_on'],number_format((float)$x['purchase_cost']-(float)$x['accumulated_depreciation'],2,'.','')]);
fputcsv($f,['Loan lender','Loan date','Outstanding principal (UGX)']);
$r=prepared_statements('SELECT l.lender,l.loan_date,l.opening_principal,COALESCE((SELECT SUM(p.principal_amount) FROM cashbook_financial_loan_payments p WHERE p.book_id=l.book_id AND p.loan_id=l.id AND p.paid_on<=?),0) repaid FROM cashbook_financial_loans l WHERE l.book_id=? AND (l.loan_date IS NULL OR l.loan_date<=?) ORDER BY l.lender','sis',[$date,$bookId,$date]);
while($x=$r->fetch_assoc())fputcsv($f,[fhCsvCell($x['lender']),$x['loan_date'],number_format((float)$x['opening_principal']-(float)$x['repaid'],2,'.','')]);
fputcsv($f,['Equity entry date','Type','Amount (UGX)']);
$r=prepared_statements('SELECT entry_date,entry_type,amount FROM cashbook_financial_equity WHERE book_id=? AND entry_date<=? ORDER BY entry_date,id','is',[$bookId,$date]);
while($x=$r->fetch_assoc())fputcsv($f,[$x['entry_date'],fhCsvCell($x['entry_type']),number_format((float)$x['amount'],2,'.','')]);

require_once __DIR__.'/../includes/capital_link.php';
$linkedCapital=khFhLinkedCapitalAt($bookId,$date);
fputcsv($f,['Draft owner capital classification','','','','',number_format($linkedCapital,2,'.','')]);
fputcsv($f,['Illustrative difference if not already in recorded equity','','','','',number_format($report['gap']-$linkedCapital,2,'.','')]);
fputcsv($f,['Do not double-count linked owner capital if already in opening equity']);
fclose($f);
