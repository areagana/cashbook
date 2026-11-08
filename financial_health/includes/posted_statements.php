<?php
/** Posted-journal-only reporting. No draft/superseded/opening-register mixing. */
function khFhPostedStatement(int $bookId,string $asOf): array {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$asOf);
    if (!$date || $date->format('Y-m-d')!==$asOf) throw new InvalidArgumentException('Invalid report date');
    $result=prepared_statements("SELECT a.id,a.code,a.name,a.account_type, COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit FROM cashbook_financial_accounts a LEFT JOIN cashbook_financial_entry_lines l ON l.account_id=a.id AND l.book_id=a.book_id AND EXISTS (SELECT 1 FROM cashbook_financial_entries e WHERE e.id=l.entry_id AND e.book_id=a.book_id AND e.status='posted' AND e.entry_date<=?) WHERE a.book_id=? GROUP BY a.id,a.code,a.name,a.account_type ORDER BY a.code,a.id",'si',[$asOf,$bookId]);
    $rows=[];$debit=0;$credit=0;$groups=['asset'=>0,'liability'=>0,'equity'=>0,'income'=>0,'expense'=>0,'other'=>0];
    while($r=$result->fetch_assoc()) {
        $r['debit']=(float)$r['debit'];$r['credit']=(float)$r['credit'];
        $debit+=(int)round($r['debit']*100);$credit+=(int)round($r['credit']*100);
        $type=strtolower(trim((string)$r['account_type']));
        $group=match($type) {
            'asset','assets'=>'asset',
            'liability','liabilities'=>'liability',
            'equity','capital'=>'equity',
            'income','revenue','sales'=>'income',
            'expense','expenses','cost_of_sales','cost of sales','cogs'=>'expense',
            default=>'other'
        };
        $r['group']=$group;
        $r['balance']=in_array($group,['liability','equity','income'],true)?$r['credit']-$r['debit']:$r['debit']-$r['credit'];
        $groups[$group]+=$r['balance'];$rows[]=$r;
    }
    $warnings=[];
    foreach ($rows as $r) {
        if (abs($r['debit'])<0.005 && abs($r['credit'])<0.005) continue;
        if ($r['group']==='asset' && $r['balance'] < -0.005) {
            $warnings[]=['code'=>'negative_asset','account'=>$r['code'],'message'=>'Asset account has a credit balance of UGX '.number_format(abs($r['balance']),2).'. Confirm opening cash, payment source and account mapping.'];
        }
        if ($r['group']==='liability' && $r['balance'] < -0.005) {
            $warnings[]=['code'=>'debit_liability','account'=>$r['code'],'message'=>'Liability account has a debit balance of UGX '.number_format(abs($r['balance']),2).'. Match payments to original creditor obligations.'];
        }
    }
    // Coverage counts are diagnostics only. Do not automatically journal historical entries.
    $coverage=['total'=>0,'linked'=>0,'unlinked'=>0];
    $cov=prepared_statements("SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN EXISTS (SELECT 1 FROM cashbook_financial_source_links sl WHERE sl.book_id=t.book_id AND sl.source_type='cashbook_transaction' AND sl.source_id=t.id) THEN 1 ELSE 0 END),0) AS linked FROM cashbook_transactions t WHERE t.book_id=? AND DATE(t.created_at)<=?",'is',[$bookId,$asOf])->fetch_assoc();
    if ($cov) {
        $coverage['total']=(int)$cov['total'];$coverage['linked']=(int)$cov['linked'];
        $coverage['unlinked']=$coverage['total']-$coverage['linked'];
    }
    if ($coverage['unlinked']>0) $warnings[]=['code'=>'unlinked','account'=>'Transactions','message'=>$coverage['unlinked'].' cashbook transactions have no current financial journal link as of the reporting date. Some may be non-accounting records or invoice adjustments.'];
    if (abs($groups['other'])>0.005) $warnings[]=['code'=>'other','account'=>'Account types','message'=>'Unclassified account types have nonzero balances.'];
    $net=$groups['income']-$groups['expense'];
    return ['rows'=>$rows,'groups'=>$groups,'debit'=>$debit/100,'credit'=>$credit/100,'difference'=>($debit-$credit)/100,'profit'=>$net,'balance_sheet_gap'=>$groups['asset']-($groups['liability']+$groups['equity']+$net),'as_of'=>$asOf,'warnings'=>$warnings,'coverage'=>$coverage];
}
