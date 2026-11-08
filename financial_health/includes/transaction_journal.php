<?php
/**
 * Phase 5C: create an accounting DRAFT for verified new cash-in and credit-sale transactions.
 * Caller MUST already have a database transaction open. This service does not commit.
 * Drafts do not change cashbook balances and are excluded from posted statements.
 */
function khFhDraftNewCashin(int $bookId, int $transactionId, int $userId): ?int
{
    if ($bookId <= 0 || $transactionId <= 0 || $userId <= 0) {
        throw new InvalidArgumentException('Invalid journal source');
    }

    // Serialize journal account creation for this book within the caller's transaction.
    $book = prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE', 'i', [$bookId]);
    if (!$book->num_rows) throw new RuntimeException('Journal book not found');

    $result = prepared_statements(
        'SELECT t.id,t.type,t.details,t.created_at,t.customer_id,t.creditor_id,t.invoice_id, '
        . 't.credit_amount,t.debit_amount,ci.amount AS receipt_amount,ci.id AS receipt_id '
        . 'FROM cashbook_transactions t '
        . 'LEFT JOIN cashbook_cashins ci ON ci.transaction_id=t.id AND ci.book_id=t.book_id '
        . 'WHERE t.id=? AND t.book_id=? FOR UPDATE', 'ii', [$transactionId,$bookId]
    );
    $source = $result->fetch_assoc();
    if (!$source) throw new RuntimeException('Source transaction not found');
    $type = (string)$source['type'];

    // Do not guess whether other_income is capital, a loan, or revenue.
    // Credit sales, purchases and outflows are integrated in later, verified pathways.
    if (!in_array($type, ['cash_sale','payment','credit_sale'], true)) return null;
    if ($type === 'credit_sale' && (int)$source['customer_id'] <= 0) return null;
    if ($type === 'credit_sale' && (int)$source['invoice_id'] > 0) return null; // Invoice may already represent the sale; review manually.
    if ($type === 'payment' && (int)$source['customer_id'] <= 0) return null;
    if ($type !== 'credit_sale' && !$source['receipt_id']) throw new RuntimeException('Missing cash-in receipt for journal source');
    if ($type === 'credit_sale' && $source['receipt_id']) throw new RuntimeException('Credit sale unexpectedly has a cash receipt');

    $amount = round((float)($type === 'credit_sale' ? $source['debit_amount'] : $source['receipt_amount']),2);
    if ($amount <= 0 || !is_finite($amount)) throw new RuntimeException('Invalid cash-in receipt amount');
    if ($type !== 'credit_sale' && abs($amount - round((float)$source['credit_amount'],2)) > 0.005) {
        throw new RuntimeException('Cash receipt and transaction totals disagree');
    }
    if ($type === 'credit_sale' && abs((float)$source['credit_amount']) > 0.005) throw new RuntimeException('Credit sale has unexpected cash credit');
    $existing = prepared_statements(
        "SELECT journal_entry_id FROM cashbook_financial_source_links WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? LIMIT 1",
        'ii',[$bookId,$transactionId]
    )->fetch_assoc();
    if ($existing) return (int)$existing['journal_entry_id'];

    $accounts = [
        ($type === 'credit_sale' ? ['FH-AR','Customer receivables','asset'] : ['FH-CASH','Cash receipts','asset']),
        ($type === 'cash_sale' || $type === 'credit_sale')
            ? ['FH-SALES','Sales revenue','income']
            : ['FH-AR','Customer receivables','asset']
    ];
    $accountIds=[];
    foreach ($accounts as [$code,$name,$accountType]) {
        $row=prepared_statements(
            'SELECT id,account_type FROM cashbook_financial_accounts WHERE book_id=? AND code=? LIMIT 1',
            'is',[$bookId,$code]
        )->fetch_assoc();
        if ($row) {
            if ($row['account_type'] !== $accountType) throw new RuntimeException('Financial account type conflict');
            $accountIds[]=(int)$row['id'];
        } else {
            $accountIds[]=(int)prepared_statements(
                'INSERT INTO cashbook_financial_accounts (book_id,code,name,account_type,active) VALUES (?,?,?,?,1)',
                'isss',[$bookId,$code,$name,$accountType]
            );
        }
    }

    $date = substr((string)$source['created_at'],0,10);
    $entryId=(int)prepared_statements(
        "INSERT INTO cashbook_financial_entries (book_id,entry_date,description,source_type,source_id,status,created_by) VALUES (?,?,?,?,?,'draft',?)",
        'isssii',[$bookId,$date,'Transaction draft: '.$type.' #'.$transactionId,'cashbook_transaction',$transactionId,$userId]
    );
    $lineSql='INSERT INTO cashbook_financial_entry_lines (book_id,entry_id,account_id,debit,credit,description) VALUES (?,?,?,?,?,?)';
    prepared_statements($lineSql,'iiidds',[$bookId,$entryId,$accountIds[0],$amount,0,$type === 'credit_sale' ? 'Credit sale receivable' : 'Cash received']);
    prepared_statements($lineSql,'iiidds',[$bookId,$entryId,$accountIds[1],0,$amount,
        ($type === 'cash_sale' || $type === 'credit_sale') ? 'Sales revenue' : 'Customer receivable settlement']);
    prepared_statements(
        "INSERT INTO cashbook_financial_source_links (book_id,source_type,source_id,classification,journal_entry_id,linked_by,linked_at,notes) VALUES (?,'cashbook_transaction',?,?,?,?,NOW(),?)",
        'iisiis',[$bookId,$transactionId,$type,$entryId,$userId,'Auto-created draft; verify before posting']
    );
    return $entryId;
}


/**
 * Phase 5D: create draft for verified new cash-out only.
 * The caller MUST have an active database transaction and owns commit/rollback.
 * No journal for unrecognized types; never infer owner drawings or loan principal.
 */
function khFhDraftNewCashout(int $bookId, int $transactionId, int $userId): ?int
{
    if ($bookId <= 0 || $transactionId <= 0 || $userId <= 0) throw new InvalidArgumentException('Invalid cash-out journal source');
    $book = prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE','i',[$bookId]);
    if (!$book->num_rows) throw new RuntimeException('Financial journal book not found');
    $row = prepared_statements(
        'SELECT t.type,t.details,t.created_at,t.debit_amount,t.item_id,t.customer_id,t.creditor_id, '
        .'co.amount AS cashout_amount,co.id AS cashout_id '
        .'FROM cashbook_transactions t LEFT JOIN cashbook_cashouts co ON co.transaction_id=t.id AND co.book_id=t.book_id '
        .'WHERE t.book_id=? AND t.id=? FOR UPDATE','ii',[$bookId,$transactionId]
    )->fetch_assoc();
    if (!$row) throw new RuntimeException('Cash-out source missing');
    $type=(string)$row['type'];
    $allowed=[
        'expense'=>['FH-EXPENSE','Operating expenses','expense'],
        'purchase'=>['FH-INVENTORY','Inventory purchases','asset'],
        'cash_purchase'=>['FH-INVENTORY','Inventory purchases','asset'],
        'borrowing'=>['FH-AR','Customer receivables','asset'],
        'creditorPayment'=>['FH-AP','Accounts payable','liability']
    ];
    if (!isset($allowed[$type])) return null;
    if (!$row['cashout_id']) throw new RuntimeException('Cash-out movement missing');
    if (in_array($type,['purchase','cash_purchase'],true) && (int)$row['item_id']<=0) throw new RuntimeException('Inventory purchase requires an item');
    if ($type==='borrowing' && (int)$row['customer_id']<=0) throw new RuntimeException('Customer borrowing requires a customer');
    if ($type==='creditorPayment' && (int)$row['creditor_id']<=0) throw new RuntimeException('Creditor payment requires a creditor');
    $amount=round((float)$row['cashout_amount'],2);
    if ($amount<=0 || !is_finite($amount) || abs($amount-round((float)$row['debit_amount'],2))>0.005) {
        throw new RuntimeException('Cash-out amounts do not reconcile');
    }
    $link=prepared_statements("SELECT journal_entry_id FROM cashbook_financial_source_links WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? LIMIT 1",'ii',[$bookId,$transactionId])->fetch_assoc();
    if ($link) return (int)$link['journal_entry_id'];
    $accountIds=[];
    foreach ([$allowed[$type],['FH-CASH','Cash receipts','asset']] as [$code,$name,$accountType]) {
        $account=prepared_statements('SELECT id,account_type FROM cashbook_financial_accounts WHERE book_id=? AND code=? LIMIT 1','is',[$bookId,$code])->fetch_assoc();
        if ($account) {
            if ($account['account_type']!==$accountType) throw new RuntimeException('Financial account type conflict: '.$code);
            $accountIds[]=(int)$account['id'];
        } else {
            $accountIds[]=(int)prepared_statements('INSERT INTO cashbook_financial_accounts (book_id,code,name,account_type,active) VALUES (?,?,?,?,1)','isss',[$bookId,$code,$name,$accountType]);
        }
    }
    $entryId=(int)prepared_statements(
        "INSERT INTO cashbook_financial_entries (book_id,entry_date,description,source_type,source_id,status,created_by) VALUES (?,?,?,?,?,'draft',?)",
        'isssii',[$bookId,substr((string)$row['created_at'],0,10),'Cash-out draft: '.$type.' #'.$transactionId,'cashbook_transaction',$transactionId,$userId]
    );
    $sql='INSERT INTO cashbook_financial_entry_lines (book_id,entry_id,account_id,debit,credit,description) VALUES (?,?,?,?,?,?)';
    prepared_statements($sql,'iiidds',[$bookId,$entryId,$accountIds[0],$amount,0,'Cash-out: '.$type]);
    prepared_statements($sql,'iiidds',[$bookId,$entryId,$accountIds[1],0,$amount,'Cash paid']);
    prepared_statements(
        "INSERT INTO cashbook_financial_source_links (book_id,source_type,source_id,classification,journal_entry_id,linked_by,linked_at,notes) VALUES (?,'cashbook_transaction',?,?,?,?,NOW(),?)",
        'iisiis',[$bookId,$transactionId,$type,$entryId,$userId,'Phase 5D draft; review classification and reconciliation before posting']
    );
    return $entryId;
}
