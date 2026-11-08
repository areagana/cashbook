<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/posting.php';
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST') throw new RuntimeException('POST required');
    fhPostGuard();
    $entryId=filter_input(INPUT_POST,'entry_id',FILTER_VALIDATE_INT);
    if (!$entryId || $entryId<1) throw new RuntimeException('Invalid journal');
    khFhPostVerifiedJournal($bookId,(int)$entryId,$userId);
    $_SESSION['success']='Journal #'.$entryId.' posted successfully';
} catch(Throwable $e) { $_SESSION['error']='Journal posting failed: '.$e->getMessage(); }
fhRedirect($bsid,'reconciliation');
