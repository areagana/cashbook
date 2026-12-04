<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/posting.php';
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('POST required');
    fhPostGuard();
    if (($_POST['trusted'] ?? '') !== '1') throw new RuntimeException('Confirm source review first');
    $mode=$_POST['mode'] ?? '';
    if (!in_array($mode,['check','post'],true)) throw new RuntimeException('Invalid action');
    $raw=$_POST['entry_ids'] ?? [];
    if (!is_array($raw) || count($raw)<1 || count($raw)>200) throw new RuntimeException('Select between 1 and 200 journals');
    $ids=[];
    foreach($raw as $id){
        if (!is_scalar($id) || !filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])) throw new RuntimeException('Invalid journal selection');
        $ids[(int)$id]=(int)$id;
    }
    $result=['posted'=>[],'checked'=>[],'skipped'=>[],'failed'=>[]];
    foreach($ids as $id){
        try {
            $entry=prepared_statements('SELECT status,source_type FROM cashbook_financial_entries WHERE book_id=? AND id=?','ii',[$bookId,$id])->fetch_assoc();
            if (!$entry || $entry['source_type']!=='cashbook_transaction') throw new RuntimeException('Transaction journal not found in this book');
            if ($entry['status']!=='draft') { $result['skipped'][$id]='Not a draft'; continue; }
            if ($mode==='check') {
                khFhPostingCheck($bookId,$id);
                $result['checked'][$id]='Passed existing posting checks (not posted)';
            } else {
                khFhPostVerifiedJournal($bookId,$id,$userId);
                $result['posted'][$id]='Posted successfully';
            }
        } catch(Throwable $e){
            error_log('KashHub bulk journal '.$id.': '.$e->getMessage());
            $result['failed'][$id]=$e instanceof mysqli_sql_exception?'Database operation failed; see server log':$e->getMessage();
        }
    }
    $_SESSION['kh_fh_bulk_post'][$bookId]=$result;
} catch(Throwable $e){ $_SESSION['error']='Bulk journal action failed: '.$e->getMessage(); }
fhRedirect($bsid,'reconciliation');
