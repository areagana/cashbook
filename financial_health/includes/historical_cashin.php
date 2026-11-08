<?php
/**
 * Phase 5I: manual, one-at-a-time historical cash-in journal drafts.
 * Never posts or modifies cashbook transactions. Review each source before drafting.
 */
require_once __DIR__.'/transaction_journal.php';

function khFhHistoricalCashinEligibility(int $bookId,int $transactionId,bool $lock=false): array {
    $suffix=$lock?' FOR UPDATE':'';
    $r=prepared_statements(
        "SELECT t.id,t.type,t.created_at,t.details,t.customer_id,t.invoice_id,t.credit_amount,t.debit_amount,"
        ." ci.id AS receipt_id,ci.amount AS receipt_amount "
        ."FROM cashbook_transactions t LEFT JOIN cashbook_cashins ci "
        ."ON ci.transaction_id=t.id AND ci.book_id=t.book_id "
        ."WHERE t.book_id=? AND t.id=?".$suffix,'ii',[$bookId,$transactionId]);
    if ($r->num_rows!==1) throw new DomainException('Transaction not found or multiple receipts; investigate source');
    $t=$r->fetch_assoc();
    if(!in_array($t['type'],['cash_sale','payment','credit_sale'],true))
        throw new DomainException('Only cash sales, customer payments and non-invoice credit sales are eligible');
    if((int)$t['invoice_id']>0) throw new DomainException('Invoice-linked transaction: manual invoice reconciliation required');
    if(in_array($t['type'],['payment','credit_sale'],true) && (int)$t['customer_id']<=0)
        throw new DomainException('Customer account is required');
    if($t['type']==='credit_sale'){
        if($t['receipt_id']!==null || abs((float)$t['credit_amount'])>0.005 || (float)$t['debit_amount']<=0)
            throw new DomainException('Credit-sale movement is inconsistent');
        $amount=(float)$t['debit_amount'];
    }else{
        if($t['receipt_id']===null || (float)$t['receipt_amount']<=0 ||
            abs((float)$t['receipt_amount']-(float)$t['credit_amount'])>0.005)
            throw new DomainException('Cash receipt is missing or disagrees with transaction');
        $amount=(float)$t['receipt_amount'];
    }
    $links=prepared_statements(
        "SELECT id FROM cashbook_financial_source_links WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? LIMIT 1",
        'ii',[$bookId,$transactionId]);
    if($links->num_rows) throw new DomainException('An active accounting source link already exists');
    // Also block historical entries that lost their active link; no duplicate drafts.
    $existing=prepared_statements(
        "SELECT id,status FROM cashbook_financial_entries WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? AND status IN ('draft','posted') LIMIT 1",
        'ii',[$bookId,$transactionId])->fetch_assoc();
    if($existing) throw new DomainException('Existing journal #'.$existing['id'].' ('.$existing['status'].') must be reconciled first');
    if(!is_finite($amount)||$amount<=0) throw new DomainException('Invalid amount');
    return ['type'=>$t['type'],'amount'=>round($amount,2),'date'=>substr($t['created_at'],0,10),'details'=>$t['details']];
}

function khFhDraftHistoricalCashin(int $bookId,int $transactionId,int $userId): int {
    global $server;
    $server->begin_transaction();
    try {
        // Same book-level serialization lock as the new-transaction journal creator.
        $b=prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE','i',[$bookId]);
        if(!$b->num_rows) throw new RuntimeException('Book not found');
        $source=khFhHistoricalCashinEligibility($bookId,$transactionId,true);
        $entry=khFhDraftNewCashin($bookId,$transactionId,$userId);
        if(!$entry) throw new RuntimeException('Journal draft could not be created');
        fhAudit($bookId,'journal',$entry,'historical_draft',null,
            ['transaction_id'=>$transactionId,'source_type'=>$source['type'],'amount'=>$source['amount']],$userId);
        $server->commit();
        return $entry;
    }catch(Throwable $e){$server->rollback();throw $e;}
}
