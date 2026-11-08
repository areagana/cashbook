<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/historical_cashin.php';
header('Content-Type: application/json; charset=utf-8');
try {
    $id=filter_input(INPUT_GET,'transaction_id',FILTER_VALIDATE_INT);
    if(!$id) throw new InvalidArgumentException('Invalid transaction ID');
    $t=prepared_statements('SELECT id,created_at,type,details,customer_id,invoice_id,credit_amount,debit_amount FROM cashbook_transactions WHERE book_id=? AND id=? LIMIT 1','ii',[$bookId,$id])->fetch_assoc();
    if(!$t) throw new RuntimeException('Transaction not found in this book');
    $r=prepared_statements('SELECT COUNT(*) AS n,COALESCE(SUM(amount),0) AS total FROM cashbook_cashins WHERE book_id=? AND transaction_id=?','ii',[$bookId,$id])->fetch_assoc();
    $ledger=prepared_statements('SELECT COUNT(*) AS n,COALESCE(SUM(debit_amount),0) AS debit,COALESCE(SUM(credit_amount),0) AS credit FROM cashbook_customer_ledger WHERE transaction_id=? AND customer_id=?','ii',[$id,(int)$t['customer_id']])->fetch_assoc();
    $existing=[];
    $rows=prepared_statements("SELECT id,status FROM cashbook_financial_entries WHERE book_id=? AND source_type='cashbook_transaction' AND source_id=? ORDER BY id DESC LIMIT 20",'ii',[$bookId,$id]);
    while($j=$rows->fetch_assoc())$existing[]=$j;
    $eligible=false;$reason='';$proposed=null;
    try {
        $check=khFhHistoricalCashinEligibility($bookId,$id);
        $eligible=true;
        $amount=number_format($check['amount'],2,'.',',');
        $isSale=$t['type']!=='payment';
        $proposed=[
          ['account'=>$t['type']==='credit_sale'?'FH-AR — Customer receivables':'FH-CASH — Cash receipts','debit'=>$amount,'credit'=>'0.00'],
          ['account'=>$isSale?'FH-SALES — Sales revenue':'FH-AR — Customer receivables','debit'=>'0.00','credit'=>$amount]
        ];
    } catch(Throwable $e){$reason=$e->getMessage();}
    $invoice=((int)$t['invoice_id']>0)?'Invoice ID #'.(int)$t['invoice_id']:null;
    echo json_encode(['success'=>true,'transaction'=>$t,'receipts'=>['count'=>(int)$r['n'],'total'=>number_format((float)$r['total'],2)],'customer_ledger'=>['count'=>(int)$ledger['n'],'debit'=>number_format((float)$ledger['debit'],2),'credit'=>number_format((float)$ledger['credit'],2)],'invoice'=>$invoice,'existing_journals'=>$existing,'eligible'=>$eligible,'status'=>$eligible?'Ready for draft review':'Needs reconciliation','reason'=>$reason,'proposed'=>$proposed]);
}catch(Throwable $e){http_response_code(422);echo json_encode(['success'=>false,'message'=>$e->getMessage()]);}
