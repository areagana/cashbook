<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/historical_cashin.php';
try {
 if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException('POST required');
 fhPostGuard();
 if (($_POST['trusted'] ?? '') !== '1') throw new RuntimeException('Confirm prior source review first');
 $date=fhDate($_POST['as_of'] ?? '');
 $raw=$_POST['transaction_ids'] ?? [];
 if (!is_array($raw) || count($raw)<1 || count($raw)>200) throw new RuntimeException('Select 1–200 transactions');
 $ids=[]; foreach($raw as $v){$id=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new RuntimeException('Invalid transaction ID');$ids[$id]=$id;}
 $results=[];
 foreach($ids as $id){
  try {
   $server->begin_transaction();
   try {
    $b=prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE','i',[$bookId]);
    if(!$b->num_rows)throw new RuntimeException('Book not found');
    $source=khFhHistoricalCashinEligibility($bookId,$id,true);
    if($source['date']>$date)throw new DomainException('Outside report date');
    $entry=khFhDraftNewCashin($bookId,$id,$userId);
    if(!$entry)throw new RuntimeException('Draft not created');
    fhAudit($bookId,'journal',$entry,'bulk_historical_draft',null,['transaction_id'=>$id,'amount'=>$source['amount'],'review_confirmed'=>true],$userId);
    $server->commit();
    $results[]=['id'=>$id,'status'=>'Created','reason'=>'Draft #'.$entry];
   }catch(Throwable $e){$server->rollback();throw $e;}
  }catch(DomainException $e){$results[]=['id'=>$id,'status'=>'Skipped','reason'=>$e->getMessage()];}
   catch(Throwable $e){error_log('FH bulk draft '.$id.': '.$e->getMessage());$results[]=['id'=>$id,'status'=>'Failed','reason'=>'Database or journal error; check server log'];}
 }
 $_SESSION['kh_fh_bulk_result']=['book'=>$bookId,'rows'=>$results];
}catch(Throwable $e){$_SESSION['error']=$e->getMessage();}
header('Location: ../?'.http_build_query(['bsid'=>$bsid,'tab'=>'integrity_audit','as_of'=>$date??date('Y-m-d')]));exit;
