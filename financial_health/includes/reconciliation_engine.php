<?php
/** Read-only source verification; caller owns authorization and any transaction. */
function khFhSourceReconcile(int $book,int $id,int $journal,bool $lock=false): void {
    $one=function(string $table) use($book,$id) {
        $r=prepared_statements("SELECT * FROM $table WHERE book_id=? AND transaction_id=?",'ii',[$book,$id]);
        if($r->num_rows!==1) throw new DomainException($table.' missing or ambiguous');
        return $r->fetch_assoc();
    };
    $eq=static function($a,$b): bool {return $a!==null && $b!==null && abs((float)$a-(float)$b)<0.005;};
    $t=prepared_statements('SELECT * FROM cashbook_transactions WHERE book_id=? AND id=?','ii',[$book,$id])->fetch_assoc();
    if(!$t || (int)$t['invoice_id']>0) throw new DomainException('Missing source or invoice workflow requires review');
    $type=$t['type'];
    $map=['cash_sale'=>['FH-CASH','FH-SALES'],'credit_sale'=>['FH-AR','FH-SALES'],'payment'=>['FH-CASH','FH-AR'],'cash_purchase'=>['FH-INVENTORY','FH-CASH'],'purchase'=>['FH-INVENTORY','FH-CASH'],'credit_purchase'=>['FH-INVENTORY','FH-AP'],'creditorPayment'=>['FH-AP','FH-CASH'],'expense'=>['FH-EXPENSE','FH-CASH'],'borrowing'=>['FH-AR','FH-CASH']];
    if(!isset($map[$type])) throw new DomainException('Unsupported classification');
    $in=in_array($type,['cash_sale','payment'],true); $out=in_array($type,['cash_purchase','purchase','creditorPayment','expense','borrowing'],true);
    $amount=round((float)$t[$in?'credit_amount':'debit_amount'],2);
    if($amount<=0) throw new DomainException('Invalid source amount');
    foreach(['cashbook_cashins'=>$in,'cashbook_cashouts'=>$out] as $table=>$required) {
        if($required){$r=$one($table);if(!$eq($r['amount'],$amount)||$r['type']!==$type) throw new DomainException('Cash movement mismatch');if($type==='creditorPayment' && (int)$r['creditor_id']!==(int)$t['creditor_id']) throw new DomainException('Cash-out creditor mismatch');}
        elseif(prepared_statements("SELECT id FROM $table WHERE book_id=? AND transaction_id=?",'ii',[$book,$id])->num_rows) throw new DomainException('Unexpected cash movement');
    }
    if(in_array($type,['credit_sale','credit_purchase'],true)&&!$eq($t['credit_amount'],0)) throw new DomainException('Unexpected cash credit');
    foreach(['customer'=>['credit_sale','payment','borrowing'],'creditor'=>['credit_purchase','creditorPayment']] as $party=>$types){
        if(!in_array($type,$types,true)) continue;
        $r=$one('cashbook_'.$party.'_ledger');$key=$party.'_id';$debit=in_array($type,['credit_sale','borrowing','creditorPayment'],true);
        if((int)$t[$key]<=0||(int)$r[$key]!==(int)$t[$key]||$r['type']!==$type||!$eq($r['debit_amount'],$debit?$amount:0)||!$eq($r['credit_amount'],$debit?0:$amount)) throw new DomainException($party.' ledger mismatch');
    }
    [$dr,$cr]=$map[$type];$expected=[$dr=>[$amount,0],$cr=>[0,$amount]];
    if(in_array($type,['purchase','cash_purchase','credit_purchase'],true)){
        $p=$one('cashbook_purchases');
        if(!$eq($p['total'],$amount)||!$eq($p['quantity'],$t['quantity'])||(int)$p['item_id']!==(int)$t['item_id']||($type==='credit_purchase'&&(int)$p['creditor_id']!==(int)$t['creditor_id'])) throw new DomainException('Purchase register mismatch');
        if(!$eq(khFhVerifiedMovementCost($book,$id,(int)$t['item_id'],(float)$t['quantity'],'stock_in',$lock),$amount)) throw new DomainException('Purchase valuation mismatch');
    }
    if(in_array($type,['cash_sale','credit_sale'],true)&&(int)$t['item_id']>0){$cost=khFhVerifiedMovementCost($book,$id,(int)$t['item_id'],(float)$t['quantity'],'stock_out',$lock);if($cost>0){$expected['FH-COGS']=[$cost,0];$expected['FH-INVENTORY']=[0,$cost];}}
    $e=prepared_statements('SELECT * FROM cashbook_financial_entries WHERE book_id=? AND id=?','ii',[$book,$journal])->fetch_assoc();
    if(!$e||$e['source_type']!=='cashbook_transaction'||(int)$e['source_id']!==$id||$e['entry_date']!==substr($t['created_at'],0,10)) throw new DomainException('Journal source/date mismatch');
    $links=prepared_statements("SELECT * FROM cashbook_financial_source_links WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=?",'ii',[$book,$id]);$link=$links->fetch_assoc();
    if($links->num_rows!==1||(int)$link['journal_entry_id']!==$journal||$link['classification']!==$type) throw new DomainException('Active source link mismatch');
    $r=prepared_statements('SELECT a.code,l.debit,l.credit FROM cashbook_financial_entry_lines l LEFT JOIN cashbook_financial_accounts a ON a.id=l.account_id AND a.book_id=l.book_id WHERE l.book_id=? AND l.entry_id=?','ii',[$book,$journal]);
    $actual=[];while($l=$r->fetch_assoc()){if(!$l['code']||$l['debit']<0||$l['credit']<0||(($l['debit']>0)==($l['credit']>0))) throw new DomainException('Invalid journal line');$k=$l['code'];$actual[$k]??=[0,0];$actual[$k][0]+=$l['debit'];$actual[$k][1]+=$l['credit'];}
    if(count($actual)!==count($expected)) throw new DomainException('Unexpected journal accounts');
    foreach($expected as $k=>$v) if(!isset($actual[$k])||!$eq($actual[$k][0],$v[0])||!$eq($actual[$k][1],$v[1])) throw new DomainException('Journal amount/classification mismatch: '.$k);
}
function khFhIntegratedReview(int $book,string $from): array {
    $rows=[];$add=function($area,$ref,$status,$detail)use(&$rows){$rows[]=compact('area','ref','status','detail');};
    $r=prepared_statements("SELECT t.id,t.type,t.created_at,COUNT(sl.id) links,MAX(e.id) journal,MAX(e.status) status FROM cashbook_transactions t LEFT JOIN cashbook_financial_source_links sl ON sl.book_id=t.book_id AND sl.source_type='cashbook_transaction' AND sl.source_id=t.id LEFT JOIN cashbook_financial_entries e ON e.book_id=t.book_id AND e.id=sl.journal_entry_id WHERE t.book_id=? GROUP BY t.id,t.type,t.created_at ORDER BY t.id",'i',[$book]);
    while($t=$r->fetch_assoc()){
        $id=(int)$t['id'];if($from!==''&&substr($t['created_at'],0,10)<$from){$add('Transaction',$id,'Historical','Before review start');continue;}
        if(!$t['links']){$add('Transaction',$id,'Review','No active journal: '.$t['type']);continue;}
        try{if((int)$t['links']!==1||!in_array($t['status'],['draft','posted'],true))throw new DomainException('Invalid active journal');khFhSourceReconcile($book,$id,(int)$t['journal']);$add('Transaction',$id,$t['status']==='posted'?'Reconciled':'Pending','Source and journal agree');}catch(DomainException $e){$add('Transaction',$id,'Discrepancy',$e->getMessage());}
    }
    foreach(['customer','creditor'] as $p){$key=$p.'_id';$ledger='cashbook_'.$p.'_ledger';$snap='cashbook_'.$p.'_balances';$sign=$p==='customer'?'debit_amount-credit_amount':'credit_amount-debit_amount';
        $r=prepared_statements("SELECT x.party,COALESCE(l.total,0) total,COALESCE(s.n,0) n,s.balance FROM (SELECT $key party FROM $ledger WHERE book_id=? UNION SELECT $key FROM $snap WHERE book_id=?) x LEFT JOIN (SELECT $key party,SUM($sign) total FROM $ledger WHERE book_id=? GROUP BY $key) l ON l.party=x.party LEFT JOIN (SELECT $key party,COUNT(*) n,MAX(balance) balance FROM $snap WHERE book_id=? GROUP BY $key) s ON s.party=x.party",'iiii',[$book,$book,$book,$book]);
        while($x=$r->fetch_assoc()){$ok=(int)$x['n']===1&&abs($x['total']-$x['balance'])<0.005;$add(ucfirst($p).' snapshot',$x['party'],$ok?'Reconciled':'Discrepancy','Ledger '.$x['total'].'; stored '.($x['balance']??'missing').'; snapshots '.$x['n']);}
    }
    return $rows;
}
