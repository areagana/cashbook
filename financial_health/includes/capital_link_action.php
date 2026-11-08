<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/capital_link.php';
require_once __DIR__.'/capital_link.php';
if ($_SERVER['REQUEST_METHOD']!=='POST') {http_response_code(405);exit('Method not allowed');}
try {
    fhPostGuard();
    $sourceId=(int)($_POST['source_id']??0);
    $confirm=(string)($_POST['confirm_personal']??'');
    if ($sourceId<1 || $confirm!=='yes') throw new InvalidArgumentException('Confirm that this is personal money contributed by the owner');
    $server->begin_transaction();
    $r=prepared_statements(
      "SELECT * FROM cashbook_financial_opening_items WHERE id=? AND book_id=? AND category='cash' FOR UPDATE",
      'ii',[$sourceId,$bookId]);
    $source=$r->fetch_assoc();
    if (!$source) throw new RuntimeException('Opening cash record not found');
    $exists=prepared_statements(
      "SELECT id FROM cashbook_financial_source_links WHERE book_id=? AND source_type='opening_cash' AND source_id=?",
      'ii',[$bookId,$sourceId])->fetch_assoc();
    if ($exists) throw new RuntimeException('This cash entry has already been classified');
    $amount=fhMoney($source['amount']);
    if ($amount<=0) throw new InvalidArgumentException('Cash entry must be greater than zero');
    $cash=khFhCapitalAccount($bookId,'1000','Cash in hand','asset');
    $capital=khFhCapitalAccount($bookId,'3000','Owner contributed capital','equity');
    $entryId=(int)prepared_statements(
      "INSERT INTO cashbook_financial_entries (book_id,entry_date,description,source_type,source_id,status,created_by)
       VALUES (?,?,?,?,?,'draft',?)",
      'isssii',[$bookId,$source['as_of_date'],'Classification of existing opening cash as owner capital','opening_cash',$sourceId,$userId]);
    prepared_statements(
      'INSERT INTO cashbook_financial_entry_lines (book_id,entry_id,account_id,debit,credit,description) VALUES (?,?,?,?,?,?)',
      'iiidds',[$bookId,$entryId,$cash,$amount,0,'Existing cash; not a new receipt']);
    prepared_statements(
      'INSERT INTO cashbook_financial_entry_lines (book_id,entry_id,account_id,debit,credit,description) VALUES (?,?,?,?,?,?)',
      'iiidds',[$bookId,$entryId,$capital,0,$amount,'Owner personal capital contribution']);
    prepared_statements(
      "INSERT INTO cashbook_financial_source_links
       (book_id,source_type,source_id,classification,journal_entry_id,linked_by,linked_at,notes)
       VALUES (?,'opening_cash',?,'owner_capital',?,?,NOW(),?)",
      'iiiis',[$bookId,$sourceId,$entryId,$userId,'Confirmed personal funds; classification only']);
    fhAudit($bookId,'capital_link',$entryId,'create',null,['source_id'=>$sourceId,'amount'=>$amount,'journal_status'=>'draft'],$userId);
    $server->commit();
    $_SESSION['success']='Opening cash classified as owner capital. Balanced draft journal created; no new cash movement posted.';
} catch(Throwable $e) {
    try{$server->rollback();}catch(Throwable $ignored){}
    error_log('KashHub capital link: '.$e->getMessage());
    $_SESSION['error']=$e instanceof RuntimeException || $e instanceof InvalidArgumentException?$e->getMessage():'Unable to classify cash record';
}
fhRedirect($bsid,'capital_links');
