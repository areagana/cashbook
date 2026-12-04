<?php
require_once __DIR__.'/inventory_cost_ledger.php';
require_once __DIR__.'/transaction_revision.php';
require_once __DIR__.'/transaction_journal.php';
/** Caller owns transaction. Conservative rebuild of transaction-linked stock only. */
function khFhRebuildItemCost(int $book,int $item,int $user, int $fromTransaction=0): array {
    prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE','i',[$book]);
    if(!prepared_statements('SELECT id FROM cashbook_items WHERE book_id=? AND id=? FOR UPDATE','ii',[$book,$item])->num_rows) throw new DomainException('Item not found');
    $old=prepared_statements('SELECT * FROM cashbook_inventory_cost_ledger WHERE book_id=? AND item_id=? ORDER BY stock_id FOR UPDATE','ii',[$book,$item])->fetch_all(MYSQLI_ASSOC);
    $rows=prepared_statements('SELECT * FROM cashbook_stocks WHERE book_id=? AND item_id=? ORDER BY id FOR UPDATE','ii',[$book,$item])->fetch_all(MYSQLI_ASSOC);
    if(!$rows && !$old) throw new DomainException('No stock movements to rebuild');
    $cut=0; $oldByStock=[];
    foreach($old as $l) {
        $sid=(int)$l['stock_id'];
        if(isset($oldByStock[$sid])) throw new DomainException('Duplicate cost ledger movement');
        $oldByStock[$sid]=$l;
    }
    if($fromTransaction) {
        foreach($rows as $r) if((string)$r['reference']===(string)$fromTransaction) {
            if($cut) throw new DomainException('Ambiguous revision movement');
            $cut=(int)$r['id'];
        }
        if(!$cut || !isset($oldByStock[$cut])) throw new DomainException('Missing revision cost record');
        // Partial revisions require an intact one-to-one historical ledger.
        if(count($rows)!==count($old)) throw new DomainException('Stock history requires separate review');
        foreach($rows as $r) {
            $l=$oldByStock[(int)$r['id']]??null;
            if(!$l || (int)$l['transaction_id']!==(int)$r['reference'] || $l['status']!=='valued') throw new DomainException('Unverified inventory history');
        }
    }
    $ids=[]; foreach($old as $l) { if((int)$l['transaction_id']<=0) throw new DomainException('Direct stock history requires separate review'); $ids[(int)$l['transaction_id']]=true; }
    foreach($rows as $s) { if(!ctype_digit((string)$s['reference']) || (int)$s['reference']<=0) throw new DomainException('Direct stock history requires separate review'); $ids[(int)$s['reference']]=true; }
    $prefixIds=[];
    if($cut) foreach($rows as $r) if((int)$r['id']<$cut) $prefixIds[(int)$r['reference']]=true;
    foreach(array_keys($ids) as $id) {
        if(isset($prefixIds[$id])) continue;
        if(prepared_statements("SELECT id FROM cashbook_financial_entries WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? AND status NOT IN ('draft','superseded') FOR UPDATE",'ii',[$book,$id])->num_rows) throw new DomainException('Posted or protected journal exists; reversal required');
        if(prepared_statements("SELECT id FROM cashbook_financial_periods WHERE book_id=? AND status<>'open' LIMIT 1 FOR UPDATE",'i',[$book])->num_rows) throw new DomainException('Book has closed periods; rebuild requires separate review');
    }
    $q=0.;$v=0.;$sources=[];$new=[];$seen=[];
    foreach($rows as $s) {
        $id=(int)$s['reference']; if(isset($seen[$id])) throw new DomainException('Multiple stock movements per transaction'); $seen[$id]=true;
        $t=prepared_statements('SELECT * FROM cashbook_transactions WHERE book_id=? AND id=? FOR UPDATE','ii',[$book,$id])->fetch_assoc();
        if(!$t || (int)$t['item_id']!==$item || (int)$t['invoice_id']>0) throw new DomainException('Missing or unsupported transaction source');
        $in=$s['transaction_type']==='stock_in'; $qty=(float)$s[$in?'quantity_in':'quantity_out'];
        if($qty<=0 || abs($qty-(float)$t['quantity'])>0.005 || (float)$s[$in?'quantity_out':'quantity_in']!=0) throw new DomainException('Stock quantity mismatch');
        if($in) {
            if(!in_array($t['type'],['cash_purchase','credit_purchase','purchase'],true)) throw new DomainException('Unsupported receipt');
            $p=prepared_statements('SELECT * FROM cashbook_purchases WHERE book_id=? AND transaction_id=? FOR UPDATE','ii',[$book,$id]);
            if($p->num_rows!==1) throw new DomainException('Purchase source missing or ambiguous'); $p=$p->fetch_assoc();
            $cost=round((float)$p['total'],2);
            if($cost<=0 || (int)$p['item_id']!==$item || abs((float)$p['quantity']-$qty)>0.005 || abs($cost-(float)$t['debit_amount'])>0.005) throw new DomainException('Purchase source mismatch');
            $q=round($q+$qty,2);$v=round($v+$cost,2);
        } else {
            if($s['transaction_type']!=='stock_out' || !in_array($t['type'],['cash_sale','credit_sale'],true) || $q<$qty) throw new DomainException('Unsupported issue or insufficient stock');
            $cost=$q==$qty?$v:round($v*$qty/$q,2);$q=round($q-$qty,2);$v=round($v-$cost,2);
        }
        if($cut && (int)$s['id']<$cut) {
            $l=$oldByStock[(int)$s['id']];
            $hash=hash('sha256',json_encode([(string)$s['reference'],$s['transaction_type'],(string)$s['quantity_in'],(string)$s['quantity_out'],(string)$s['balance'],(string)$s['unit_cost'],(string)$s['total_cost']]));
            if($l['movement_hash']!==$hash || $l['value_after']===null || $l['movement_cost']===null || $l['quantity_after']===null || abs($q-(float)$s['balance'])>0.005 || abs($q-(float)$l['quantity_after'])>0.005 || abs($v-(float)$l['value_after'])>0.005 || abs($cost-(float)$l['movement_cost'])>0.005 || abs($cost-(float)$s['total_cost'])>0.005) throw new DomainException('Protected inventory history does not reconcile');
            continue;
        }
        if($cut) prepared_statements('UPDATE cashbook_stocks SET balance=? WHERE book_id=? AND id=?','dii',[$q,$book,(int)$s['id']]);
        if(!$cut && abs($q-(float)$s['balance'])>0.005) throw new DomainException('Physical stock history does not reconcile');
        prepared_statements('UPDATE cashbook_stocks SET unit_cost=?,total_cost=? WHERE book_id=? AND id=?','ddii',[round($cost/$qty,6),$cost,$book,(int)$s['id']]);
        $m=prepared_statements('SELECT * FROM cashbook_stocks WHERE book_id=? AND id=?','ii',[$book,(int)$s['id']])->fetch_assoc();
        $hash=hash('sha256',json_encode([(string)$m['reference'],$m['transaction_type'],(string)$m['quantity_in'],(string)$m['quantity_out'],(string)$m['balance'],(string)$m['unit_cost'],(string)$m['total_cost']]));
        $new[]=[$book,$item,(int)$s['id'],$id,'valued','Reconciled from source',$hash,$q,$v,$q>0?round($v/$q,6):0,$cost]; $sources[$id]=$t['type'];
    }
    foreach($old as $l) if(!isset($seen[(int)$l['transaction_id']]) && prepared_statements('SELECT id FROM cashbook_transactions WHERE book_id=? AND id=?','ii',[$book,(int)$l['transaction_id']])->num_rows) throw new DomainException('Ledger source still exists without stock movement');
    if($cut) prepared_statements('DELETE FROM cashbook_inventory_cost_ledger WHERE book_id=? AND item_id=? AND stock_id>=?','iii',[$book,$item,$cut]);
    else prepared_statements('DELETE FROM cashbook_inventory_cost_ledger WHERE book_id=? AND item_id=?','ii',[$book,$item]);
    foreach($new as $r) prepared_statements('INSERT INTO cashbook_inventory_cost_ledger (book_id,item_id,stock_id,transaction_id,status,reason,movement_hash,quantity_after,value_after,average_cost,movement_cost) VALUES (?,?,?,?,?,?,?,?,?,?,?)','iiiisssdddd',$r);
    foreach($sources as $id=>$type) {
        khFhRetireDraftForSource($book,$id,$user,'edit');
        $entry=$type==='credit_purchase'?khFhDraftCreditPurchase($book,$id,$user):(in_array($type,['cash_sale','credit_sale'],true)?khFhDraftNewCashin($book,$id,$user):khFhDraftNewCashout($book,$id,$user));
        if(!$entry) throw new DomainException('Cannot regenerate draft for transaction '.$id);
    }
    prepared_statements('INSERT INTO cashbook_financial_audit (book_id,entity_type,entity_id,action,before_json,after_json,user_id) VALUES (?,?,?,?,?,?,?)','isisssi',[$book,'inventory',$item,'rebuild_cost',json_encode($cut?array_values(array_filter($old,static fn($l)=>(int)$l['stock_id'] >= $cut)):$old,JSON_THROW_ON_ERROR),json_encode($new,JSON_THROW_ON_ERROR),$user]);
    return ['quantity'=>$q,'value'=>$v,'movements'=>count($new)];
}
/** Temporary fail-closed guard until stock edit/delete reversal is implemented. */
function khFhGuardStockRevision(int $book,int $transaction): void {
    prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE','i',[$book]);
    if(prepared_statements('SELECT id FROM cashbook_inventory_cost_ledger WHERE book_id=? AND (transaction_id=? OR item_id IN (SELECT item_id FROM cashbook_stocks WHERE book_id=? AND reference=?)) LIMIT 1 FOR UPDATE','iiis',[$book,$transaction,$book,(string)$transaction])->num_rows) throw new DomainException('Cost-ledger stock changes require controlled reconciliation; transaction unchanged.');
}

/** Return the single supported item; caller owns transaction. */
function khFhStockRevisionItem(int $book,int $id): int {
    prepared_statements('SELECT id FROM cashbook_books WHERE id=? FOR UPDATE','i',[$book]);
    $t=prepared_statements('SELECT * FROM cashbook_transactions WHERE book_id=? AND id=? FOR UPDATE','ii',[$book,$id])->fetch_assoc();
    if(!$t) throw new DomainException('Transaction missing');
    if((int)$t['invoice_id']>0) throw new DomainException('Invoice-linked changes require separate reconciliation');
    if(prepared_statements("SELECT id FROM cashbook_financial_periods WHERE book_id=? AND status<>'open' AND starts_on<=DATE(?) AND ends_on>=DATE(?)",'iss',[$book,$t['created_at'],$t['created_at']])->num_rows) throw new DomainException('Closed accounting period');
    $r=prepared_statements('SELECT * FROM cashbook_stocks WHERE book_id=? AND reference=? FOR UPDATE','is',[$book,(string)$id]);
    if(!$r->num_rows) { khFhGuardStockRevision($book,$id); return 0; }
    if($r->num_rows!==1 || !in_array($t['type'],['cash_purchase','credit_purchase','purchase','cash_sale','credit_sale'],true)) throw new DomainException('Unsupported stock revision');
    $m=$r->fetch_assoc(); $item=(int)$m['item_id'];
    if($item!==(int)$t['item_id']) throw new DomainException('Stock item mismatch');
    khFhVerifiedMovementCost($book,$id,$item,(float)$t['quantity'],in_array($t['type'],['cash_sale','credit_sale'],true)?'stock_out':'stock_in');
    $first=prepared_statements('SELECT balance,quantity_in,quantity_out FROM cashbook_stocks WHERE book_id=? AND item_id=? ORDER BY id LIMIT 1 FOR UPDATE','ii',[$book,$item])->fetch_assoc();
    if(abs((float)$first['balance']-(float)$first['quantity_in']+(float)$first['quantity_out'])>0.005) throw new DomainException('Unverified opening stock');
    return $item;
}
function khFhSyncRevisedStock(int $book,int $item,int $user,int $fromTransaction=0): array {
    if(!$fromTransaction) {
    $rows=prepared_statements('SELECT * FROM cashbook_stocks WHERE book_id=? AND item_id=? ORDER BY id FOR UPDATE','ii',[$book,$item]);
    $q=0.; while($r=$rows->fetch_assoc()) {
        $q=round($q+(float)$r['quantity_in']-(float)$r['quantity_out'],2);
        if($q<0) throw new DomainException('Revision would create negative stock');
        prepared_statements('UPDATE cashbook_stocks SET balance=? WHERE book_id=? AND id=?','dii',[$q,$book,(int)$r['id']]);
    }
    }
    $result=khFhRebuildItemCost($book,$item,$user,$fromTransaction);
    $q=$result['quantity'];
    $b=prepared_statements('SELECT id FROM cashbook_item_stock_balances WHERE book_id=? AND item_id=? FOR UPDATE','ii',[$book,$item]);
    if($b->num_rows>1) throw new DomainException('Duplicate item balance');
    if($b->num_rows) prepared_statements('UPDATE cashbook_item_stock_balances SET balance=? WHERE book_id=? AND item_id=?','dii',[$q,$book,$item]);
    else prepared_statements('INSERT INTO cashbook_item_stock_balances (book_id,item_id,balance) VALUES (?,?,?)','iid',[$book,$item,$q]);
    return $result;
}

function khFhRebuildCreditorAfterDelete(int $book,int $creditor): void {
    if(!prepared_statements('SELECT id FROM cashbook_creditors WHERE book_id=? AND id=? FOR UPDATE','ii',[$book,$creditor])->num_rows) throw new DomainException('Creditor missing');
    $r=prepared_statements('SELECT id,credit_amount,debit_amount FROM cashbook_creditor_ledger WHERE book_id=? AND creditor_id=? ORDER BY created_at,id FOR UPDATE','ii',[$book,$creditor]);
    $balance=0.; while($l=$r->fetch_assoc()) { $balance=round($balance+(float)$l['credit_amount']-(float)$l['debit_amount'],2); prepared_statements('UPDATE cashbook_creditor_ledger SET balance=? WHERE book_id=? AND id=?','dii',[$balance,$book,(int)$l['id']]); }
    if(saveCreditorBalance($creditor,$balance,date('Y-m-d H:i:s'))===false) throw new DomainException('Creditor balance save failed');
}
