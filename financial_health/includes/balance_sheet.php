<?php
/**
 * Phase 4: evidence-led balance sheet based on ONE selected opening snapshot.
 * No inferred KashHub cash, invoice or inventory valuations; no automatic plugs.
 */
function khFhSnapshot(int $bookId, string $date): array {
    $categories = [
      'cash'=>['Cash in hand','asset','current'],
      'bank'=>['Bank and mobile money','asset','current'],
      'inventory'=>['Inventory','asset','current'],
      'receivables'=>['Customer receivables','asset','current'],
      'fixed_assets'=>['Fixed assets (net)','asset','noncurrent'],
      'other_assets'=>['Other assets','asset','noncurrent'],
      'supplier_payables'=>['Supplier payables','liability','current'],
      'short_term_loans'=>['Short-term loans','liability','current'],
      'long_term_loans'=>['Long-term loans','liability','noncurrent'],
      'accrued_expenses'=>['Accrued expenses','liability','current'],
      'other_liabilities'=>['Other liabilities','liability','noncurrent'],
      'other_equity'=>['Recorded opening equity','equity','equity']
    ];
    $totals=['asset'=>0.0,'liability'=>0.0,'equity'=>0.0];
    $subtotals=['current_assets'=>0.0,'current_liabilities'=>0.0];
    $status=['verified'=>0,'estimated'=>0,'unverified'=>0];
    $lines=[];$rows=[];
    $r=prepared_statements(
      'SELECT id,category,description,amount,verification_status,evidence_reference FROM cashbook_financial_opening_items WHERE book_id=? AND as_of_date=? ORDER BY category,id',
      'is',[$bookId,$date]);
    while ($x=$r->fetch_assoc()) {
        $rows[]=$x;
        if (!isset($categories[$x['category']])) continue;
        [$label,$kind,$term]=$categories[$x['category']];
        $amount=(float)$x['amount'];
        $totals[$kind]+=$amount;
        if ($kind==='asset' && $term==='current') $subtotals['current_assets']+=$amount;
        if ($kind==='liability' && $term==='current') $subtotals['current_liabilities']+=$amount;
        if (isset($status[$x['verification_status']])) $status[$x['verification_status']]++;
        $lines[]=['label'=>$label,'kind'=>$kind,'term'=>$term,'amount'=>$amount,
          'description'=>$x['description'],'verification'=>$x['verification_status'],'reference'=>$x['evidence_reference']];
    }
    $gap=round($totals['asset']-$totals['liability']-$totals['equity'],2);
    return compact('date','totals','subtotals','status','lines','gap','rows');
}
function khFhDates(int $bookId): array {
    $r=prepared_statements('SELECT DISTINCT as_of_date FROM cashbook_financial_opening_items WHERE book_id=? ORDER BY as_of_date DESC','i',[$bookId]);
    $dates=[];while($row=$r->fetch_assoc())$dates[]=$row['as_of_date'];return $dates;
}
function khFhEvidenceChecks(int $bookId,string $date): array {
    // Cross-check available supporting schedules without merging them into snapshot.
    $checks=[];
    $r=prepared_statements('SELECT COALESCE(SUM(purchase_cost-accumulated_depreciation),0) AS total,COUNT(*) AS n FROM cashbook_financial_assets WHERE book_id=? AND (acquired_on IS NULL OR acquired_on<=?)','is',[$bookId,$date])->fetch_assoc();
    $checks['asset_register']=['amount'=>(float)$r['total'],'count'=>(int)$r['n']];
    // Loans: repayments only through snapshot date. Null loan dates are flagged.
    $r=prepared_statements('SELECT COALESCE(SUM(l.opening_principal),0) AS original,COUNT(*) AS n FROM cashbook_financial_loans l WHERE l.book_id=? AND (l.loan_date IS NULL OR l.loan_date<=?)','is',[$bookId,$date])->fetch_assoc();
    $pay=prepared_statements('SELECT COALESCE(SUM(p.principal_amount),0) AS total FROM cashbook_financial_loan_payments p INNER JOIN cashbook_financial_loans l ON l.id=p.loan_id AND l.book_id=p.book_id WHERE p.book_id=? AND p.paid_on<=? AND (l.loan_date IS NULL OR l.loan_date<=?)','iss',[$bookId,$date,$date])->fetch_assoc();
    $checks['loans']=['amount'=>round((float)$r['original']-(float)$pay['total'],2),'count'=>(int)$r['n']];
    return $checks;
}
