<?php
require_once __DIR__.'/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed'); }
$tab = (string)($_POST['tab']??'assets');
if (!in_array($tab,['assets','loans'],true)) $tab='assets';
try {
 fhPostGuard();
 $action=(string)($_POST['action']??'');
 $id=(int)($_POST['id']??0);
 $server->begin_transaction();
 if ($tab==='assets') {
  $table='cashbook_financial_assets';
  if ($action==='save') {
   $name=trim((string)($_POST['name']??''));
   if ($name==='' || mb_strlen($name)>180) throw new InvalidArgumentException('Asset name is required (max 180 characters)');
   $date=($_POST['acquired_on']??'')!==''?fhDate($_POST['acquired_on']):null;
   $cost=fhMoney($_POST['purchase_cost']??'0');
   $depr=fhMoney($_POST['accumulated_depreciation']??'0');
   if ($depr>$cost) throw new InvalidArgumentException('Depreciation cannot exceed purchase cost');
   $funding=(string)($_POST['funding_source']??'unknown');
   if (!in_array($funding,['loan','owner','business','mixed','unknown'],true)) throw new InvalidArgumentException('Invalid funding source');
   $notes=trim((string)($_POST['notes']??''));
   if ($id) {
    $before=fhRecord($table,$id,$bookId);
    if (!$before) throw new RuntimeException('Asset not found in this book');
    prepared_statements('UPDATE cashbook_financial_assets SET name=?,acquired_on=?,purchase_cost=?,accumulated_depreciation=?,funding_source=?,notes=? WHERE id=? AND book_id=?',
     'ssddssii',[$name,$date,$cost,$depr,$funding,$notes,$id,$bookId]);
    fhAudit($bookId,'asset',$id,'update',$before,fhRecord($table,$id,$bookId),$userId);
   } else {
    $id=prepared_statements('INSERT INTO cashbook_financial_assets (book_id,name,acquired_on,purchase_cost,accumulated_depreciation,funding_source,notes,created_by) VALUES (?,?,?,?,?,?,?,?)',
    'issddssi',[$bookId,$name,$date,$cost,$depr,$funding,$notes,$userId]);
    fhAudit($bookId,'asset',$id,'create',null,fhRecord($table,$id,$bookId),$userId);
   }
  } elseif ($action==='delete') {
   $before=fhRecord($table,$id,$bookId);
   if (!$before) throw new RuntimeException('Asset not found');
   prepared_statements('DELETE FROM cashbook_financial_assets WHERE id=? AND book_id=?','ii',[$id,$bookId]);
   fhAudit($bookId,'asset',$id,'delete',$before,null,$userId);
  } else throw new InvalidArgumentException('Invalid action');
 } else {
  $table='cashbook_financial_loans';
  if ($action==='save') {
   $lender=trim((string)($_POST['lender']??''));
   if ($lender==='' || mb_strlen($lender)>180) throw new InvalidArgumentException('Lender is required (max 180 characters)');
   $principal=fhMoney($_POST['principal']??'0');
   $opening=fhMoney($_POST['opening_principal']??'0');
   $date=($_POST['loan_date']??'')!==''?fhDate($_POST['loan_date']):null;
   $due=($_POST['due_date']??'')!==''?fhDate($_POST['due_date']):null;
   if ($date && $due && $due<$date) throw new InvalidArgumentException('Due date cannot precede loan date');
   $notes=trim((string)($_POST['notes']??''));
   if ($id) {
    $before=fhRecord($table,$id,$bookId);
    if (!$before) throw new RuntimeException('Loan not found');
    $paid=prepared_statements('SELECT COALESCE(SUM(principal_amount),0) AS paid FROM cashbook_financial_loan_payments WHERE loan_id=? AND book_id=?','ii',[$id,$bookId])->fetch_assoc();
    if ($opening < (float)$paid['paid']) throw new InvalidArgumentException('Opening principal cannot be less than repayments');
    prepared_statements('UPDATE cashbook_financial_loans SET lender=?,principal=?,opening_principal=?,loan_date=?,due_date=?,notes=? WHERE id=? AND book_id=?',
     'sddsssii',[$lender,$principal,$opening,$date,$due,$notes,$id,$bookId]);
    fhAudit($bookId,'loan',$id,'update',$before,fhRecord($table,$id,$bookId),$userId);
   } else {
    $id=prepared_statements('INSERT INTO cashbook_financial_loans (book_id,lender,principal,opening_principal,loan_date,due_date,notes,created_by) VALUES (?,?,?,?,?,?,?,?)',
    'isddsssi',[$bookId,$lender,$principal,$opening,$date,$due,$notes,$userId]);
    fhAudit($bookId,'loan',$id,'create',null,fhRecord($table,$id,$bookId),$userId);
   }
  } elseif ($action==='repay') {
   $loan=fhRecord($table,$id,$bookId);
   if (!$loan) throw new RuntimeException('Loan not found');
   $paidOn=fhDate($_POST['paid_on']??'');
   $principalPaid=fhMoney($_POST['principal_amount']??'0');
   $interest=fhMoney($_POST['interest_amount']??'0');
   $fees=fhMoney($_POST['fees_amount']??'0');
   if ($principalPaid+$interest+$fees<=0) throw new InvalidArgumentException('Repayment must be greater than zero');
   $paid=prepared_statements('SELECT COALESCE(SUM(principal_amount),0) AS paid FROM cashbook_financial_loan_payments WHERE loan_id=? AND book_id=?','ii',[$id,$bookId])->fetch_assoc();
   if ($principalPaid > round((float)$loan['opening_principal']-(float)$paid['paid'],2)+0.001) throw new InvalidArgumentException('Principal repayment exceeds outstanding principal');
   $notes=trim((string)($_POST['notes']??''));
   $pid=prepared_statements('INSERT INTO cashbook_financial_loan_payments (book_id,loan_id,paid_on,principal_amount,interest_amount,fees_amount,notes) VALUES (?,?,?,?,?,?,?)',
   'iisddds',[$bookId,$id,$paidOn,$principalPaid,$interest,$fees,$notes]);
   fhAudit($bookId,'loan_payment',$pid,'create',null,['loan_id'=>$id,'principal_amount'=>$principalPaid,'interest_amount'=>$interest,'fees_amount'=>$fees,'paid_on'=>$paidOn],$userId);
  } elseif ($action==='delete') {
   $before=fhRecord($table,$id,$bookId);
   if (!$before) throw new RuntimeException('Loan not found');
   $payments=prepared_statements('SELECT COUNT(*) AS n FROM cashbook_financial_loan_payments WHERE loan_id=? AND book_id=?','ii',[$id,$bookId])->fetch_assoc();
   if ((int)$payments['n']>0) throw new RuntimeException('Loan has repayments and cannot be deleted');
   prepared_statements('DELETE FROM cashbook_financial_loans WHERE id=? AND book_id=?','ii',[$id,$bookId]);
   fhAudit($bookId,'loan',$id,'delete',$before,null,$userId);
  } else throw new InvalidArgumentException('Invalid action');
 }
 $server->commit();
 $_SESSION['success']='Financial record saved successfully.';
} catch (Throwable $e) {
 try { $server->rollback(); } catch(Throwable $ignored) {}
 error_log('Financial Health: '.$e->getMessage());
 $_SESSION['error']=$e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : 'Unable to save record.';
}
fhRedirect($bsid,$tab);
