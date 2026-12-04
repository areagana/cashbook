<?php
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/inventory_reconcile.php';
if(!$canEdit){http_response_code(403);exit('Editing not permitted');}
$message='';
if($_SERVER['REQUEST_METHOD']==='POST') {
    try { fhPostGuard(); if(($_POST['confirm']??'')!=='1') throw new DomainException('Confirmation required');
        $server->begin_transaction(); $r=khFhRebuildItemCost($bookId,(int)($_POST['item_id']??0),$userId); $server->commit();
        $message='Rebuilt '.$r['movements'].' movements; quantity '.$r['quantity'].'; value '.fhAmount($r['value']).'. Drafts only.';
    } catch(Throwable $e){$server->rollback();$message='No changes saved: '.$e->getMessage();}
}
$items=prepared_statements('SELECT id,name FROM cashbook_items WHERE book_id=? ORDER BY name','i',[$bookId]);
?><!doctype html><html><meta charset="utf-8"><title>Inventory reconciliation</title><body style="font:16px system-ui;max-width:760px;margin:40px auto;padding:16px"><h1>Inventory reconciliation</h1><p>Rebuild one item from surviving transaction-linked stock movements. Posted journals, closed periods and unsupported stock history block the operation.</p><p><?=fhEsc($message)?></p><form method="post"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>"><label>Item <select name="item_id" required><option value="">Select item</option><?php while($i=$items->fetch_assoc()){?><option value="<?=(int)$i['id']?>"><?=fhEsc($i['name'])?></option><?php }?></select></label><p><label><input type="checkbox" name="confirm" value="1" required> I reviewed the source transactions and authorize rebuilding draft accounting records.</label></p><button>Reconcile selected item</button></form><p><a href="../?<?=fhEsc(http_build_query(['bsid'=>$bsid,'tab'=>'reconciliation']))?>">Return to Financial Health</a></p></body></html>
