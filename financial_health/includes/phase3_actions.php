<?php
require_once __DIR__.'/bootstrap.php';
if ($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); exit; }
$tab=(string)($_POST['tab']??'');
if (!in_array($tab,['equity','opening'],true)) { http_response_code(400); exit; }
try {
 fhPostGuard();
 $action=(string)($_POST['action']??'save'); $id=(int)($_POST['id']??0);
 $table=$tab==='equity'?'cashbook_financial_equity':'cashbook_financial_opening_items';
 $server->begin_transaction();
 $old=$id?fhRecord($table,$id,$bookId):null;
 if ($id && !$old) throw new RuntimeException('Record not found');
 if ($action==='delete') {
  if (!$id) throw new InvalidArgumentException('Invalid record');
  prepared_statements("DELETE FROM `$table` WHERE id=? AND book_id=?",'ii',[$id,$bookId]);
  fhAudit($bookId,$tab,$id,'delete',$old,null,$userId);
 } elseif ($action==='save') {
  $amount=fhMoney($_POST['amount']??'');
  if ($amount<=0) throw new InvalidArgumentException('Amount must be greater than zero');
  $notes=trim((string)($_POST['notes']??''));
  if ($tab==='equity') {
   $date=fhDate($_POST['entry_date']??'');
   $type=(string)($_POST['entry_type']??'');
   if (!in_array($type,['capital_contribution','owner_drawings','opening_capital','opening_retained_earnings'],true)) throw new InvalidArgumentException('Invalid entry type');
   if ($id) prepared_statements('UPDATE cashbook_financial_equity SET entry_date=?,entry_type=?,amount=?,notes=? WHERE id=? AND book_id=?','ssdsii',[$date,$type,$amount,$notes,$id,$bookId]);
   else $id=prepared_statements('INSERT INTO cashbook_financial_equity (book_id,entry_date,entry_type,amount,notes,created_by) VALUES (?,?,?,?,?,?)','issdsi',[$bookId,$date,$type,$amount,$notes,$userId]);
  } else {
   $date=fhDate($_POST['as_of_date']??'');
   $category=(string)($_POST['category']??'');
   $allowed=['cash','bank','inventory','receivables','fixed_assets','other_assets','supplier_payables','short_term_loans','long_term_loans','accrued_expenses','other_liabilities','other_equity'];
   if (!in_array($category,$allowed,true)) throw new InvalidArgumentException('Invalid category');
   $description=trim((string)($_POST['description']??''));
   if ($description==='' || strlen($description)>180) throw new InvalidArgumentException('Description required (max 180 characters)');
   $status=(string)($_POST['verification_status']??'unverified');
   if (!in_array($status,['verified','estimated','unverified'],true)) throw new InvalidArgumentException('Invalid verification status');
   $evidence=trim((string)($_POST['evidence_reference']??''));
   if (strlen($evidence)>255) throw new InvalidArgumentException('Evidence reference too long');
   if ($id) prepared_statements('UPDATE cashbook_financial_opening_items SET as_of_date=?,category=?,description=?,amount=?,verification_status=?,evidence_reference=?,notes=? WHERE id=? AND book_id=?','sssdsssii',[$date,$category,$description,$amount,$status,$evidence,$notes,$id,$bookId]);
   else $id=prepared_statements('INSERT INTO cashbook_financial_opening_items (book_id,as_of_date,category,description,amount,verification_status,evidence_reference,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?)','isssdsssi',[$bookId,$date,$category,$description,$amount,$status,$evidence,$notes,$userId]);
  }
  fhAudit($bookId,$tab,$id,$old?'update':'create',$old,fhRecord($table,$id,$bookId),$userId);
 } else throw new InvalidArgumentException('Invalid action');
 $server->commit(); $_SESSION['success']='Financial record saved.';
} catch(Throwable $e) {
 try {$server->rollback();} catch(Throwable $ignored) {}
 error_log('KashHub Phase 3: '.$e->getMessage());
 $_SESSION['error']=$e->getMessage();
}
fhRedirect($bsid,$tab);
