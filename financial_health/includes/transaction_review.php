<?php
/** Financial Health transaction classification review. READ-ONLY: never posts a journal. */
function khFhReviewClassification(array $r): array {
    $type=(string)$r['type'];
    $amount=(float)($r['cash_in'] ?: $r['cash_out']);
    $hasIn=(int)$r['cashin_rows']>0;
    $hasOut=(int)$r['cashout_rows']>0;
    if ($hasIn && $hasOut) return ['Conflict','Cash-in and cash-out rows share this transaction; investigate','review'];
    if (!$hasIn && !$hasOut) {
        if ($type === 'credit_sale') return ['Receivables / Sales','Non-cash sale: debit receivables; credit sales. Check for invoice duplication','partial'];
        if ($type === 'invoice_edit') return ['Invoice adjustment','Non-cash invoice change: review signed adjustment and original invoice before journaling','review'];
        return ['Unlinked','No cash movement row. May be a non-cash transaction or incomplete source','review'];
    }
    if ($hasIn && $amount <= 0) return ['Invalid','Cash-in amount is zero or negative','review'];
    if ($hasOut && $amount <= 0) return ['Invalid','Cash-out amount is zero or negative','review'];
    if ($hasIn) {
        switch ($type) {
            case 'cash_sale': return ['Cash / Sales','Debit cash; credit sales. Stock cost of sales requires separate inventory valuation','partial'];
            case 'payment': return [(int)$r['customer_id']>0?'Cash / Receivables':'Unverified collection', 'Debit cash; credit customer receivables. Verify linked invoice and ledger','partial'];
            case 'creditorInjection': return ['Cash / Creditor liability','Debit cash; credit payable only after confirming creditor funds were received','review'];
            case 'other_income': return ['Cash / Other income','Debit cash; credit other income; confirm category is not capital or loan','review'];
            default: return ['Unmapped cash-in','No verified accounting rule for this type','review'];
        }
    }
    switch ($type) {
        case 'purchase':
        case 'cash_purchase': return ['Inventory / Cash','Debit inventory; credit cash. Match purchase and stock valuation before posting','partial'];
        case 'expense': return ['Expense / Cash','Debit expense; credit cash; verify category is not an asset or drawings','review'];
        case 'borrowing': return ['Customer receivable / Cash','Debit receivable; credit cash; check customer ledger','partial'];
        case 'creditorPayment': return ['Creditor payable / Cash','Debit payable; credit cash; confirm creditor ledger direction','review'];
        default: return ['Unmapped cash-out','No verified accounting rule for this type','review'];
    }
}
function khFhTransactionReview(int $bookId,string $from,string $to,int $limit=300): array {
    $limit=max(1,min(1000,$limit));
    // Aggregate side tables before joining to avoid multiplying transaction rows.
    $sql="SELECT t.id,t.book_id,t.type,t.details,t.created_at,t.customer_id,t.creditor_id,
            t.credit_amount,t.debit_amount,t.invoice_id,
            COALESCE(ci.n,0) AS cashin_rows,COALESCE(ci.amount,0) AS cash_in,
            COALESCE(co.n,0) AS cashout_rows,COALESCE(co.amount,0) AS cash_out,
            l.classification AS existing_classification,l.journal_entry_id,
            e.status AS journal_status
          FROM cashbook_transactions t
          LEFT JOIN (SELECT book_id,transaction_id,COUNT(*) n,SUM(amount) amount
                     FROM cashbook_cashins GROUP BY book_id,transaction_id) ci
                 ON ci.book_id=t.book_id AND ci.transaction_id=t.id
          LEFT JOIN (SELECT book_id,transaction_id,COUNT(*) n,SUM(amount) amount
                     FROM cashbook_cashouts GROUP BY book_id,transaction_id) co
                 ON co.book_id=t.book_id AND co.transaction_id=t.id
          LEFT JOIN cashbook_financial_source_links l
                 ON l.book_id=t.book_id AND l.source_type='cashbook_transaction' AND l.source_id=t.id
          LEFT JOIN cashbook_financial_entries e
                 ON e.id=l.journal_entry_id AND e.book_id=t.book_id
          WHERE t.book_id=? AND t.created_at>=? AND t.created_at<DATE_ADD(?, INTERVAL 1 DAY)
          ORDER BY t.created_at DESC,t.id DESC LIMIT $limit";
    $res=prepared_statements($sql,'iss',[$bookId,$from,$to]);
    $out=[];
    while($r=$res->fetch_assoc()) {
        [$label,$explanation,$state]=khFhReviewClassification($r);
        $r['suggested_classification']=$label;
        $r['explanation']=$explanation;
        $r['review_state']=$state;
        $out[]=$r;
    }
    return $out;
}
