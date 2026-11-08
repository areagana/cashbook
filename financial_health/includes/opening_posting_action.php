<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/opening_posting.php';
try{
 if($_SERVER['REQUEST_METHOD']!=='POST') throw new RuntimeException('POST required');
 fhPostGuard();
 $openingId=filter_input(INPUT_POST,'opening_id',FILTER_VALIDATE_INT);
 $entryId=filter_input(INPUT_POST,'entry_id',FILTER_VALIDATE_INT);
 if(!$openingId || !$entryId) throw new RuntimeException('Invalid opening item or journal');
 khFhPostOpeningCapital($bookId,(int)$openingId,(int)$entryId,$userId);
 $_SESSION['success']='Opening capital journal #'.$entryId.' posted successfully';
}catch(Throwable $e){$_SESSION['error']='Opening capital posting failed: '.$e->getMessage();}
fhRedirect($bsid,'integrity_audit');
