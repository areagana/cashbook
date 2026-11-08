<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/historical_cashin.php';
try {
    if($_SERVER['REQUEST_METHOD']!=='POST') throw new RuntimeException('POST required');
    fhPostGuard();
    $id=filter_input(INPUT_POST,'transaction_id',FILTER_VALIDATE_INT);
    if(!$id) throw new RuntimeException('Invalid transaction ID');
    $entry=khFhDraftHistoricalCashin($bookId,(int)$id,$userId);
    $_SESSION['success']='Draft journal #'.$entry.' created for historical transaction #'.$id.'. Review before posting.';
}catch(Throwable $e){
    $_SESSION['error']='Historical draft not created: '.$e->getMessage();
}
fhRedirect($bsid,'integrity_audit');
