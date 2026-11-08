<?php
/** Post an existing opening-capital draft only after validating the exact source and lines. */
function khFhCheckOpeningCapital(int $bookId,int $openingId,int $entryId,bool $lock=false): array {
 $suffix=$lock?' FOR UPDATE':'';
 $o=prepared_statements('SELECT * FROM cashbook_financial_opening_items WHERE book_id=? AND id=?'.$suffix,'ii',[$bookId,$openingId])->fetch_assoc();
 if(!$o || $o['category']!=='cash' || (float)$o['amount']<=0) throw new RuntimeException('Invalid opening cash source');
 $links=prepared_statements("SELECT * FROM cashbook_financial_source_links WHERE book_id=? AND source_type='opening_cash' AND source_id=?".$suffix,'ii',[$bookId,$openingId]);
 if($links->num_rows!==1) throw new RuntimeException('Opening cash source link missing or ambiguous');
 $link=$links->fetch_assoc();
 if($link['classification']!=='owner_capital' || (int)$link['journal_entry_id']!==$entryId) throw new RuntimeException('Owner capital source link mismatch');
 $e=prepared_statements('SELECT * FROM cashbook_financial_entries WHERE book_id=? AND id=?'.$suffix,'ii',[$bookId,$entryId])->fetch_assoc();
 if(!$e || $e['status']!=='draft' || $e['source_type']!=='opening_cash' || (int)$e['source_id']!==$openingId) throw new RuntimeException('Opening journal is not the linked draft');
 if(substr((string)$e['entry_date'],0,10)!==substr((string)$o['as_of_date'],0,10)) throw new RuntimeException('Opening date mismatch');
 $period=prepared_statements("SELECT id FROM cashbook_financial_periods WHERE book_id=? AND starts_on<=? AND ends_on>=? AND status<>'open' LIMIT 1",'iss',[$bookId,$e['entry_date'],$e['entry_date']])->fetch_assoc();
 if($period) throw new RuntimeException('Accounting period is closed');
 $lines=prepared_statements('SELECT l.debit,l.credit,a.code,a.active FROM cashbook_financial_entry_lines l LEFT JOIN cashbook_financial_accounts a ON a.id=l.account_id AND a.book_id=l.book_id WHERE l.book_id=? AND l.entry_id=?','ii',[$bookId,$entryId]);
 $totalD=0;$totalC=0;$cash=0;$capital=0;$count=0;
 while($l=$lines->fetch_assoc()){
  $count++;$d=(float)$l['debit'];$c=(float)$l['credit'];
  if(!$l['code'] || (int)$l['active']!==1 || $d<0 || $c<0 || ($d>0 && $c>0) || ($d==0 && $c==0)) throw new RuntimeException('Invalid journal line');
  $totalD+=$d;$totalC+=$c;
  if($l['code']==='1000' && $d>0) $cash+=$d;
  if($l['code']==='3000' && $c>0) $capital+=$c;
 }
 $amount=round((float)$o['amount'],2);
 if($count!==2 || abs($totalD-$amount)>0.005 || abs($totalC-$amount)>0.005 || abs($cash-$amount)>0.005 || abs($capital-$amount)>0.005) throw new RuntimeException('Journal must debit account 1000 and credit account 3000 for the exact opening amount');
 return ['amount'=>$amount];
}
function khFhPostOpeningCapital(int $bookId,int $openingId,int $entryId,int $userId): void {
 global $server;
 $server->begin_transaction();
 try{
  $check=khFhCheckOpeningCapital($bookId,$openingId,$entryId,true);
  // Read affected_rows from the statement itself before closing it.
  // prepared_statements() closes its statement and returns only true for UPDATE.
  $stmt = $server->prepare("UPDATE cashbook_financial_entries SET status='posted' WHERE book_id=? AND id=? AND status='draft'");
  if (!$stmt) throw new RuntimeException('Unable to prepare opening journal posting: '.$server->error);
  try {
   $stmt->bind_param('ii', $bookId, $entryId);
   if (!$stmt->execute()) throw new RuntimeException('Opening journal posting failed: '.$stmt->error);
   $updated = $stmt->affected_rows;
  } finally {
   $stmt->close();
  }
  if ($updated !== 1) throw new RuntimeException('Journal status changed during posting; please refresh the audit and check its current status');
  fhAudit($bookId,'journal',$entryId,'post_opening_capital',['status'=>'draft'],['status'=>'posted','opening_id'=>$openingId,'amount'=>$check['amount']],$userId);
  $server->commit();
 }catch(Throwable $e){$server->rollback();throw $e;}
}
