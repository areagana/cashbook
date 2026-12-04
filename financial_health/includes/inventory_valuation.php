<?php
/** Phase 5K: non-posting, conservative perpetual weighted-average inventory valuation. */
function khFhInventoryValuation(int $bookId, string $asOf): array {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$asOf);
    if(!$date || $date->format('Y-m-d')!==$asOf) throw new InvalidArgumentException('Invalid report date');
    $cutoff=$date->modify('+1 day')->format('Y-m-d');
    // Stock ledger lacks an event date: reference transaction dates are used where available.
    // Undated rows are flagged and excluded from financial valuation, not silently dated today.
    $items=prepared_statements('SELECT id,name,units FROM cashbook_items WHERE book_id=? ORDER BY name,id','i',[$bookId]);
    $rows=[]; $summary=['items'=>0,'reliable_items'=>0,'uncertain_items'=>0,'known_value'=>0.0,'known_cogs'=>0.0,'known_sales'=>0.0,'unknown_stock_rows'=>0];
    while($item=$items->fetch_assoc()) {
        $id=(int)$item['id']; $qty=0.0;$value=0.0;$cogs=0.0;$sales=0.0;$warnings=[];$uncertain=false;$movements=0;
        $ledger=prepared_statements("SELECT s.id,s.transaction_type,s.quantity_in,s.quantity_out,s.unit_cost,s.total_cost,s.reference,
            t.created_at AS movement_date,t.type AS source_type
            FROM cashbook_stocks s LEFT JOIN cashbook_transactions t
              ON t.book_id=s.book_id AND t.id=CASE WHEN s.reference REGEXP '^[0-9]+$' THEN CAST(s.reference AS UNSIGNED) ELSE 0 END
            WHERE s.book_id=? AND s.item_id=? ORDER BY COALESCE(t.created_at,'9999-12-31'),s.id",'ii',[$bookId,$id]);
        while($m=$ledger->fetch_assoc()) {
            if(!$m['movement_date']) { $warnings['undated']='Stock movement(s) have no matching dated transaction reference'; $uncertain=true;$summary['unknown_stock_rows']++;continue; }
            if(substr($m['movement_date'],0,10)>=$cutoff) continue;
            $movements++;
            $in=(float)$m['quantity_in'];$out=(float)$m['quantity_out'];
            if($m['transaction_type']==='stock_in') {
                if($in<=0) {$warnings['invalid_in']='Non-positive stock-in quantity';$uncertain=true;continue;}
                $cost=null;
                if($m['total_cost']!==null && (float)$m['total_cost']>0) $cost=(float)$m['total_cost'];
                elseif($m['unit_cost']!==null && (float)$m['unit_cost']>0) $cost=(float)$m['unit_cost']*$in;
                else {
                    // Only use purchase cost if source transaction maps to exactly one purchase for this item.
                    $p=prepared_statements('SELECT total,quantity FROM cashbook_purchases WHERE book_id=? AND item_id=? AND transaction_id=?','iii',[$bookId,$id,(int)$m['reference']]);
                    if($p->num_rows===1) { $purchase=$p->fetch_assoc();
                        if(abs((float)$purchase['quantity']-$in)<0.011 && (float)$purchase['total']>0) $cost=(float)$purchase['total'];
                    }
                }
                if($cost===null) {$warnings['missing_cost']='Stock-in movement(s) lack a verified purchase cost';$uncertain=true;}
                else $value+=$cost;
                $qty+=$in;
            } elseif($m['transaction_type']==='stock_out') {
                if($out<=0) {$warnings['invalid_out']='Non-positive stock-out quantity';$uncertain=true;continue;}
                if($qty+0.00001<$out) {$warnings['negative']='Stock-out exceeds available quantity; opening stock may be missing';$uncertain=true;}
                $avg=$qty>0?$value/$qty:0;
                if($qty>0) { $issueCost=$avg*$out;$value-=$issueCost; }
                else $issueCost=0;
                if($m['source_type']==='cash_sale' || $m['source_type']==='credit_sale') $cogs+=$issueCost;
                else {$warnings['other_out']='Non-sale stock-outs require classification before recognizing expense';$uncertain=true;}
                $qty-=$out;
            } else {$warnings['type']='Unknown stock movement type';$uncertain=true;}
        }
        // Stock sales without a matched movement are not automatically assigned a cost.
        $r=prepared_statements("SELECT COUNT(*) n FROM cashbook_transactions WHERE book_id=? AND item_id=? AND type IN ('cash_sale','credit_sale') AND created_at<?",'iis',[$bookId,$id,$cutoff])->fetch_assoc();
        if((int)$r['n']>0 && $movements===0) {$warnings['sales']='Sales exist without dated stock movements';$uncertain=true;}
        if($qty < -0.00001) {$warnings['negative_balance']='Calculated stock is negative';$uncertain=true;}
        if($value < -0.005) {$warnings['negative_value']='Calculated inventory value is negative';$uncertain=true;}
        $summary['items']++;
        if($uncertain) $summary['uncertain_items']++; else { $summary['reliable_items']++;$summary['known_value']+=$value;$summary['known_cogs']+=$cogs; }
        $rows[]=['id'=>$id,'name'=>$item['name'],'units'=>$item['units'],'qty'=>$qty,'value'=>$value,'cogs'=>$cogs,'avg'=>$qty>0?$value/$qty:0,'reliable'=>!$uncertain,'warnings'=>array_values($warnings),'movements'=>$movements];
    }
    return ['rows'=>$rows,'summary'=>$summary,'as_of'=>$asOf];
}
