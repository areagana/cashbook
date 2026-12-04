<?php
/** Phase 5K.3: caller owns transaction; item lock must precede stock mutation. */
function khFhCaptureInventoryCost(int $book, int $item, int $transaction, string $direction, float $qty, ?int $directStockId = null): array
{
    if ($qty <= 0 || !is_finite($qty)) throw new DomainException('Invalid stock quantity.');
    $rows = prepared_statements('SELECT id,reference,transaction_type,quantity_in,quantity_out,balance,unit_cost,total_cost FROM cashbook_stocks WHERE book_id=? AND item_id=? ORDER BY id FOR UPDATE','ii',[$book,$item]);
    $ledger = prepared_statements('SELECT * FROM cashbook_inventory_cost_ledger WHERE book_id=? AND item_id=? ORDER BY stock_id FOR UPDATE','ii',[$book,$item]);
    $old=[]; while ($r=$ledger->fetch_assoc()) $old[(int)$r['stock_id']]=$r;
    $movements=[]; while ($r=$rows->fetch_assoc()) $movements[]=$r;
    $matches=array_values(array_filter($movements,fn($r)=>($directStockId !== null ? (int)$r['id']===$directStockId : (string)$r['reference']===(string)$transaction) && $r['transaction_type']===$direction));
    if(count($matches)!==1) throw new DomainException('Expected one linked inventory movement.');
    $current=$matches[0]; $id=(int)$current['id'];
    $actual=(float)$current[$direction==='stock_in'?'quantity_in':'quantity_out'];
    if(abs($actual-$qty)>0.005) throw new DomainException('Inventory movement quantity mismatch.');
    if(isset($old[$id])) throw new DomainException('Inventory movement already captured.');
    $fingerprint=static function(array $r): string { return hash('sha256',json_encode([(string)$r['reference'],$r['transaction_type'],(string)$r['quantity_in'],(string)$r['quantity_out'],(string)$r['balance'],(string)$r['unit_cost'],(string)$r['total_cost']])); };
    $q=0.0; $v=0.0; $reason=''; $seen=0;
    foreach($movements as $r){
        if((int)$r['id']===$id) continue;
        $prior=$old[(int)$r['id']]??null;
        if((int)$r['id']>$id || !$prior || $prior['status']!=='valued' || $prior['movement_hash']!==$fingerprint($r)) { $reason='Unverified or changed prior inventory movement'; break; }
        $q=(float)$prior['quantity_after']; $v=(float)$prior['value_after']; $seen++;
    }
    if($seen!==count($old)) $reason='Prior inventory ledger does not match stock history';
    $after=round($q+($direction==='stock_in'?$qty:-$qty),2);
    if(abs($after-(float)$current['balance'])>0.005) $reason='Opening or running stock balance is unverified';
    if($direction==='stock_out' && $after<0) {
        if($reason==='') throw new DomainException('Insufficient valued stock for this sale.');
        $reason='Insufficient or unverified stock';
    }
    $cost=null; $unit=null; $value=null; $average=null;
    if($reason==='') {
        if($direction==='stock_in') {
            $cost=(float)$current['total_cost'];
            if($current['total_cost']===null || $cost<=0) { if($directStockId===null) throw new DomainException('Missing purchase acquisition cost.'); $reason='Direct receipt has no verified cost'; } else {
            $unit=round($cost/$qty,6); $value=round($v+$cost,2); }
        } else {
            if($q<=0) throw new DomainException('No valued inventory available.');
            $unit=round($v/$q,6); $cost=$after===0.0?$v:round($v*$qty/$q,2); $value=round($v-$cost,2);
        }
        $average=$after>0?round($value/$after,6):0;
    }
    if($reason!=='') { $cost=$unit=$value=$average=null; }
    if($direction==='stock_out') {
        prepared_statements('UPDATE cashbook_stocks SET unit_cost=?,total_cost=? WHERE id=? AND book_id=?','ddii',[$unit,$cost,$id,$book]);
    }
    $current=prepared_statements('SELECT id,reference,transaction_type,quantity_in,quantity_out,balance,unit_cost,total_cost FROM cashbook_stocks WHERE id=? AND book_id=?','ii',[$id,$book])->fetch_assoc();
    $status=$reason===''?'valued':'pending';
    prepared_statements('INSERT INTO cashbook_inventory_cost_ledger (book_id,item_id,stock_id,transaction_id,status,reason,movement_hash,quantity_after,value_after,average_cost,movement_cost) VALUES (?,?,?,?,?,?,?,?,?,?,?)','iiiisssdddd',[$book,$item,$id,$transaction,$status,$reason,$fingerprint($current),$status==='valued'?$after:null,$value,$average,$cost]);
    return ['status'=>$status,'reason'=>$reason,'unit_cost'=>$unit,'total_cost'=>$cost];
}
