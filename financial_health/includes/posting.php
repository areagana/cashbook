<?php
/** Phase 5F: controlled posting of verified transaction draft journals. */
function khFhPostingCheck(int $bookId, int $entryId, bool $lock=false): array {
    $suffix=$lock?' FOR UPDATE':'';
    $entry=prepared_statements('SELECT * FROM cashbook_financial_entries WHERE book_id=? AND id=?'.$suffix,'ii',[$bookId,$entryId])->fetch_assoc();
    if (!$entry) throw new RuntimeException('Journal not found in this book');
    if ($entry['status']!=='draft') throw new RuntimeException('Only draft journals may be posted');
    if ($entry['source_type']!=='cashbook_transaction') throw new RuntimeException('This posting workflow only supports cashbook transaction journals');
    $sourceId=(int)$entry['source_id'];
    $source=prepared_statements('SELECT id,type,invoice_id FROM cashbook_transactions WHERE book_id=? AND id=? LIMIT 1','ii',[$bookId,$sourceId])->fetch_assoc();
    if (!$source) throw new RuntimeException('Original transaction no longer exists');
    if ((int)$source['invoice_id']>0) throw new RuntimeException('Invoice-linked transactions require invoice reconciliation before posting');
    $link=prepared_statements("SELECT id FROM cashbook_financial_source_links WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? AND journal_entry_id=? LIMIT 1",'iii',[$bookId,$sourceId,$entryId])->fetch_assoc();
    if (!$link) throw new RuntimeException('Current source link does not match this journal');
    $period=prepared_statements("SELECT id FROM cashbook_financial_periods WHERE book_id=? AND starts_on<=? AND ends_on>=? AND status<>'open' LIMIT 1",'iss',[$bookId,$entry['entry_date'],$entry['entry_date']])->fetch_assoc();
    if ($period) throw new RuntimeException('Accounting period is not open');
    $lines=prepared_statements('SELECT l.id,l.debit,l.credit,l.account_id,a.id AS valid_account,a.active FROM cashbook_financial_entry_lines l LEFT JOIN cashbook_financial_accounts a ON a.id=l.account_id AND a.book_id=l.book_id WHERE l.book_id=? AND l.entry_id=? ORDER BY l.id','ii',[$bookId,$entryId]);
    $debit=0; $credit=0; $count=0;
    while ($line=$lines->fetch_assoc()) {
        $count++;
        if (!$line['valid_account'] || (int)$line['active']!==1) throw new RuntimeException('Journal contains an invalid or inactive account');
        $d=(float)$line['debit'];$c=(float)$line['credit'];
        if ($d<0 || $c<0 || ($d>0 && $c>0) || ($d==0 && $c==0)) throw new RuntimeException('Journal has invalid debit/credit lines');
        $debit+=round($d*100); $credit+=round($c*100);
    }
    if ($count<2 || $debit<=0 || $debit!==$credit) throw new RuntimeException('Journal is not balanced');
    return ['entry'=>$entry,'lines'=>$count,'amount'=>$debit/100];
}
function khFhPostVerifiedJournal(int $bookId,int $entryId,int $userId): void {
    global $server;
    $server->begin_transaction();
    try {
        $check=khFhPostingCheck($bookId,$entryId,true);
        // Recheck book scoped status on the same transaction; never post a superseded draft.
        prepared_statements("UPDATE cashbook_financial_entries SET status='posted' WHERE id=? AND book_id=? AND status='draft'",'ii',[$entryId,$bookId]);
        fhAudit($bookId,'journal',$entryId,'post',['status'=>'draft'],['status'=>'posted','amount'=>$check['amount']],$userId);
        $server->commit();
    } catch(Throwable $e) { $server->rollback(); throw $e; }
}
