<?php
/** Phase 5K.1: checks NEW purchase stock-in inside the caller's active transaction. */
function khFhVerifyNewPurchaseStock(int $bookId,int $transId,int $itemId,float $qty,float $amount,string $type,int $creditorId): void {
    if ($bookId<=0 || $transId<=0 || $itemId<=0 || $qty<=0 || $amount<=0 || !is_finite($amount)) {
        throw new DomainException('Invalid new purchase stock values.');
    }
    $purchase=prepared_statements(
        'SELECT id,quantity,total,type,creditor_id FROM cashbook_purchases WHERE book_id=? AND transaction_id=? FOR UPDATE',
        'ii',[$bookId,$transId]);
    if ($purchase->num_rows!==1) throw new DomainException('Purchase source is missing or duplicated.');
    $p=$purchase->fetch_assoc();
    if (abs((float)$p['quantity']-$qty)>0.005 || abs((float)$p['total']-$amount)>0.005 || $p['type']!==$type) {
        throw new DomainException('Purchase values do not match the saved source.');
    }
    if ($type==='credit_purchase' && (int)$p['creditor_id']!==$creditorId) {
        throw new DomainException('Creditor differs from purchase source.');
    }
    $stock=prepared_statements(
        "SELECT id,quantity_in,quantity_out FROM cashbook_stocks WHERE book_id=? AND item_id=? AND reference=? AND transaction_type='stock_in' FOR UPDATE",
        'iis',[$bookId,$itemId,(string)$transId]);
    if ($stock->num_rows!==1) throw new DomainException('Expected exactly one stock-in movement for the new purchase.');
    $row=$stock->fetch_assoc();
    if (abs((float)$row['quantity_in']-$qty)>0.005 || abs((float)$row['quantity_out'])>0.005) {
        throw new DomainException('New purchase stock movement quantity is inconsistent.');
    }
    // Amount includes any costs the user has entered into the purchase total.
    // This is the recorded acquisition cost, not a reconstructed historical price.
    $unitCost=round($amount/$qty,4);
    prepared_statements('UPDATE cashbook_stocks SET unit_cost=?,total_cost=? WHERE id=? AND book_id=?',
        'ddii',[$unitCost,$amount,(int)$row['id'],$bookId]);
    $verified=prepared_statements('SELECT unit_cost,total_cost FROM cashbook_stocks WHERE id=? AND book_id=?',
        'ii',[(int)$row['id'],$bookId])->fetch_assoc();
    if (!$verified || abs((float)$verified['total_cost']-$amount)>0.005) {
        throw new DomainException('Stock acquisition cost could not be verified.');
    }
    if ($type==='cash_purchase') {
        $cash=prepared_statements('SELECT id,amount FROM cashbook_cashouts WHERE book_id=? AND transaction_id=? FOR UPDATE',
            'ii',[$bookId,$transId]);
        if ($cash->num_rows!==1 || abs((float)$cash->fetch_assoc()['amount']-$amount)>0.005)
            throw new DomainException('Cash purchase payment is missing or inconsistent.');
    } else {
        $ledger=prepared_statements('SELECT id,credit_amount FROM cashbook_creditor_ledger WHERE book_id=? AND transaction_id=? AND creditor_id=? FOR UPDATE',
            'iii',[$bookId,$transId,$creditorId]);
        if ($ledger->num_rows!==1 || abs((float)$ledger->fetch_assoc()['credit_amount']-$amount)>0.005)
            throw new DomainException('Credit purchase creditor entry is missing or inconsistent.');
    }
}
