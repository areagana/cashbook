<?php
    $jsonAction = in_array($_REQUEST['action'] ?? '', ['SaveForm','deleteStockRecord'], true);
    if ($jsonAction) { ob_start(); ini_set('display_errors','0'); }
    require_once(__dir__.'/../../assets/functions.php');
    function khStockReply(array $data, int $code=200): void { if(ob_get_level()) ob_clean(); http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($data); exit; }
    if(isVerified())
    {
        $user = auth();
        if(isset($_REQUEST['action']) && !empty($_REQUEST['action']))
        {
            $action = request('action');

            switch($action)
            {
                case 'ItemDetails':
                    $id=(int)request('item_id');
                    $item=itemFind($id);
                    if(!$item || !khCan('stock.view',(int)$item->book_id)){echo '<div class="alert alert-danger">Stock item not found or access denied.</div>';break;}
                    $esc=static fn($value)=>htmlspecialchars((string)($value??''),ENT_QUOTES,'UTF-8');
                    $fmt=static fn($value)=>number_format((float)$value,2);
                    $sql="SELECT id,created_at,transaction_type,quantity_in,quantity_out,balance,reference,unit_cost,total_cost
                          FROM cashbook_stocks WHERE item_id=? AND book_id=? ORDER BY id ASC";
                    $res=prepared_statements($sql,'ii',[(int)$item->id,(int)$item->book_id]);
                    $movements=[];$totalIn=0;$totalOut=0;
                    if($res){while($record=$res->fetch_assoc()){
                        $totalIn+=(float)$record['quantity_in'];$totalOut+=(float)$record['quantity_out'];
                        $movements[]=$record;
                    }}
                    $balanceResult=prepared_statements('SELECT balance FROM cashbook_item_stock_balances WHERE item_id=? AND book_id=? LIMIT 1','ii',[(int)$item->id,(int)$item->book_id]);
                    $balanceRow=$balanceResult?$balanceResult->fetch_assoc():null;
                    $balance=(float)($balanceRow['balance']??0);
                    $stockStatus=$balance<0?'Negative stock':($balance==0?'Out of stock':($balance<10?'Low stock':'In stock'));
                    ?>
                    <style>
                    .kh-stock-detail{font-family:Arial,sans-serif;color:#253347;font-size:13px}
                    .kh-stock-detail *{box-sizing:border-box}.kh-stock-detail .kh-detail-top{display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:16px}
                    .kh-stock-detail h3{font-size:19px;font-weight:800;margin:0}.kh-stock-detail .kh-sub{color:#667085;font-size:12px;margin-top:4px}
                    .kh-stock-detail .kh-metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:14px 0 18px}
                    .kh-stock-detail .kh-metric{border:1px solid #d9e2e7;border-left:3px solid #176b51;padding:12px;background:#fff}
                    .kh-stock-detail .kh-metric small{display:block;color:#667085;font-weight:700;text-transform:uppercase;font-size:10px;margin-bottom:6px}
                    .kh-stock-detail .kh-metric strong{font-size:18px;font-weight:800;font-variant-numeric:tabular-nums}
                    .kh-stock-detail .kh-table-wrap{overflow-x:auto;border:1px solid #d9e2e7}
                    .kh-stock-detail table{width:100%;border-collapse:collapse;min-width:760px;font-size:12px}
                    .kh-stock-detail th,.kh-stock-detail td{padding:10px 9px;border-bottom:1px solid #e4e9ee;text-align:left}
                    .kh-stock-detail th{background:#edf4f1;color:#244c3d;font-size:11px;text-transform:uppercase}
                    .kh-stock-detail .kh-num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
                    .kh-stock-detail .kh-empty{text-align:center;padding:25px;color:#667085}
                    .kh-stock-detail .kh-pill{display:inline-block;padding:4px 8px;background:#eef4f1;color:#176b51;font-weight:700}
                    .kh-stock-form{font-family:Arial,sans-serif;color:#253347}.kh-stock-form .kh-form-heading{padding:12px 14px;background:#edf4f1;border-left:3px solid #176b51;margin-bottom:16px}
                    .kh-stock-form .kh-form-heading strong{display:block;font-size:15px}.kh-stock-form .kh-form-heading small{color:#667085}
                    .kh-stock-form .kh-form-field{margin-bottom:14px}.kh-stock-form label{font-size:12px;font-weight:700;margin-bottom:6px;display:block}
                    .kh-stock-form input.form-control{border-radius:2px}.kh-stock-form .kh-form-actions{display:flex;justify-content:flex-end;gap:8px;border-top:1px solid #e4e9ee;padding-top:12px}
                    @media(max-width:650px){.kh-stock-detail .kh-metrics{grid-template-columns:repeat(2,minmax(0,1fr))}.kh-stock-detail .kh-metric strong{font-size:15px}}
                    </style>
                    <div class="kh-stock-detail">
                        <div class="kh-detail-top">
                            <div><h3><?=$esc($item->name);?></h3><div class="kh-sub">Stock movement history · <?=$esc($item->units);?> · Item #<?=(int)$item->id;?></div></div>
                            <div class="d-flex flex-wrap" style="gap:6px">
                                <button type="button" class="btn btn-sm btn-flat btn-outline-primary stock-control" data-id="<?=(int)$item->id;?>" data-type="stock_in"><i class="fa fa-plus-circle"></i> Add Stock</button>
                                <button type="button" class="btn btn-sm btn-flat btn-outline-danger stock-control" data-id="<?=(int)$item->id;?>" data-type="stock_out"><i class="fa fa-minus-circle"></i> Issue Stock</button>
                            </div>
                        </div>
                        <div class="kh-metrics">
                            <div class="kh-metric"><small>Available Balance</small><strong><?=$fmt($balance);?> <?=$esc($item->units);?></strong></div>
                            <div class="kh-metric"><small>Total Received</small><strong><?=$fmt($totalIn);?></strong></div>
                            <div class="kh-metric"><small>Total Issued</small><strong><?=$fmt($totalOut);?></strong></div>
                            <div class="kh-metric"><small>Stock Status</small><span class="kh-pill"><?=$esc($stockStatus);?></span></div>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2"><strong>STOCK MOVEMENT HISTORY</strong><small class="text-muted"><?=count($movements);?> records</small></div>
                        <div class="kh-table-wrap"><table><thead><tr><th>#</th><th>Date</th><th>Movement</th><th>Reference</th><th class="kh-num">Qty In</th><th class="kh-num">Qty Out</th><th class="kh-num">Balance</th><th>Action</th></tr></thead><tbody>
                        <?php if($movements):foreach($movements as $index=>$record):?>
                            <tr><td><?=$index+1;?></td><td><?=!empty($record['created_at'])?$esc(date('d M Y',strtotime($record['created_at']))):'—';?></td>
                            <td><?=$esc(str_replace('_',' ',ucwords((string)$record['transaction_type'],'_')));?></td><td><?=$esc($record['reference']?:'—');?></td>
                            <td class="kh-num"><?=((float)$record['quantity_in']!=0)?$fmt($record['quantity_in']):'—';?></td>
                            <td class="kh-num"><?=((float)$record['quantity_out']!=0)?$fmt($record['quantity_out']):'—';?></td>
                            <td class="kh-num"><strong><?=$fmt($record['balance']);?></strong></td>
                            <td><small class="text-muted">Protected</small></td></tr>
                        <?php endforeach;else:?><tr><td colspan="8" class="kh-empty">No stock movements have been recorded for this item.</td></tr><?php endif;?></tbody></table></div>
                        <small class="text-muted d-block mt-2">Balances shown in history are stored movement balances. Historical adjustments may require stock reconciliation.</small>
                    </div>
                    <?php
                    break;

                case 'stock_in':
                case 'stock_out':
                    $movementType=$action;
                    $item=itemFind((int)request('id'));
                    if(!$item || !khCan('stock.view',(int)$item->book_id)){echo '<div class="alert alert-danger">Stock item not found or access denied.</div>';break;}
                    if(!khCan('stock.manage',(int)$item->book_id)){http_response_code(403); exit('Access denied.');}
                    $isStockIn=$movementType==='stock_in';
                    $formId=$isStockIn?'AddStockForm':'IssueStockForm';
                    $saveClass=$isStockIn?'saveNewStock':'saveIssueStock';
                    $heading=$isStockIn?'Receive Stock':'Issue Stock';
                    $esc=static fn($value)=>htmlspecialchars((string)($value??''),ENT_QUOTES,'UTF-8');
                    ?>
                    <div class="kh-stock-form">
                        <div class="kh-form-heading"><strong><?=$heading;?></strong><small><?=$esc($item->name);?> · <?=$esc($item->units);?></small></div>
                        <form id="<?=$formId;?>" method="post">
                            <input type="hidden" name="book_id" value="<?=(int)$item->book_id;?>">
                            <input type="hidden" name="type" value="<?=$movementType;?>">
                            <input type="hidden" name="item_id" id="item_id" value="<?=(int)$item->id;?>">
                            <input type="hidden" name="form" value="<?=$formId;?>">
                            <input type="hidden" id="item_title" value="<?=$esc($item->name);?>">
                            <input type="hidden" name="action" value="SaveForm">
                            <input type="hidden" name="movement_token" value="<?=bin2hex(random_bytes(16));?>">
                            <div class="kh-form-field"><label for="quantity">Quantity (<?=$esc($item->units);?>)</label><input type="number" name="quantity" id="quantity" class="form-control" min="0.01" step="0.01" required placeholder="Enter quantity"></div>
                            <?php if($isStockIn):?><div class="alert alert-info">Use New Purchase for purchased goods. Direct receipts without verified cost remain pending valuation.</div><div class="kh-form-field"><label for="unit_cost">Cost per <?=$esc($item->units);?> (UGX)</label><input type="number" name="unit_cost" id="unit_cost" class="form-control" min="0" step="0.01" placeholder="Optional verified unit cost"></div><?php endif;?>
                            <div class="kh-form-actions"><button type="submit" class="btn btn-flat btn-success <?=$saveClass;?>"><i class="fa fa-check"></i> Save <?=$heading;?></button></div>
                        </form>
                    </div>
                    <?php
                    break;

                case 'SaveForm':
                    if ($_SERVER['REQUEST_METHOD'] !== 'POST') khStockReply(['success'=>false,'message'=>'POST required.'],405);
                    $form=request('form');
                    $itemId=(int)request('item_id'); $bookId=(int)request('book_id');
                    $item=itemFind($itemId);
                    if(!$item || (int)$item->book_id!==$bookId || !khCan('stock.manage',$bookId)) khStockReply(['success'=>false,'message'=>'Access denied.'],403);
                    if(!in_array($form,['AddStockForm','IssueStockForm'],true)) khStockReply(['success'=>false,'message'=>'Invalid stock form.'],400);
                    $direction=$form==='AddStockForm'?'stock_in':'stock_out';
                    $raw=request('quantity'); $rawCost=request('unit_cost');
                    $token=(string)request('movement_token');
                    if(!is_numeric($raw) || !is_finite((float)$raw) || (float)$raw<=0 || (float)$raw>99999999.99 || abs((float)$raw-round((float)$raw,2))>0.000001 || !preg_match('/^[a-f0-9]{32}$/D',$token)) khStockReply(['success'=>false,'message'=>'Invalid quantity or form token. Reload the form.'],422);
                    $qty=round((float)$raw,2); $unit=null; $total=null;
                    if($direction==='stock_in' && $rawCost!==null && $rawCost!=='') {
                        if(!is_numeric($rawCost) || !is_finite((float)$rawCost) || (float)$rawCost<=0 || (float)$rawCost>99999999.99 || abs((float)$rawCost-round((float)$rawCost,2))>0.000001) khStockReply(['success'=>false,'message'=>'Enter a positive unit cost with at most two decimals, or leave blank.'],422);
                        $unit=round((float)$rawCost,2); $total=round($unit*$qty,2);
                        if($total>9999999999.99 || $total<=0) khStockReply(['success'=>false,'message'=>'Total cost outside supported range.'],422);
                    }
                    $reference='DIRECT-'.$token;
                    try {
                        require_once __DIR__.'/../../financial_health/includes/inventory_cost_ledger.php';
                        $server->begin_transaction();
                        khFhAssertOpenPeriod($bookId,date('Y-m-d'));
                        $lock=prepared_statements('SELECT id FROM cashbook_items WHERE id=? AND book_id=? FOR UPDATE','ii',[$itemId,$bookId]);
                        if(!$lock->num_rows) throw new DomainException('Item not found.');
                        $existing=prepared_statements('SELECT id,transaction_type,quantity_in,quantity_out,unit_cost FROM cashbook_stocks WHERE book_id=? AND item_id=? AND reference=? FOR UPDATE','iis',[$bookId,$itemId,$reference])->fetch_assoc();
                        if($existing){
                            if($existing['transaction_type']!==$direction || abs((float)$existing[$direction==='stock_in'?'quantity_in':'quantity_out']-$qty)>0.005 || ($direction==='stock_in' && (($existing['unit_cost']===null)!==($unit===null) || abs((float)$existing['unit_cost']-(float)$unit)>0.005))) throw new DomainException('Form already used with different values.');
                            $server->commit(); khStockReply(['success'=>true,'message'=>'Stock movement already saved.']);
                        }
                        $last=prepared_statements('SELECT balance FROM cashbook_stocks WHERE book_id=? AND item_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE','ii',[$bookId,$itemId])->fetch_assoc();
                        $balance=(float)($last['balance']??0); $after=round($balance+($direction==='stock_in'?$qty:-$qty),2);
                        if($after<0 || $after>99999999.99) throw new DomainException('Insufficient stock or balance outside supported range.');
                        $in=$direction==='stock_in'?$qty:0; $out=$direction==='stock_out'?$qty:0;
                        $id=prepared_statements('INSERT INTO cashbook_stocks (book_id,item_id,transaction_type,quantity_in,quantity_out,balance,unit_cost,total_cost,reference,user_id) VALUES (?,?,?,?,?,?,?,?,?,?)','iisdddddsi',[$bookId,$itemId,$direction,$in,$out,$after,$unit,$total,$reference,(int)$user->id]);
                        $snapshot=prepared_statements('SELECT id FROM cashbook_item_stock_balances WHERE book_id=? AND item_id=? FOR UPDATE','ii',[$bookId,$itemId]);
                        if($snapshot->num_rows>1) throw new DomainException('Duplicate stock balance records require reconciliation.');
                        if($snapshot->num_rows) prepared_statements('UPDATE cashbook_item_stock_balances SET balance=? WHERE book_id=? AND item_id=?','dii',[$after,$bookId,$itemId]);
                        else prepared_statements('INSERT INTO cashbook_item_stock_balances (book_id,item_id,balance) VALUES (?,?,?)','iid',[$bookId,$itemId,$after]);
                        $valuation=khFhCaptureInventoryCost($bookId,$itemId,0,$direction,$qty,$id);
                        $server->commit();
                        khStockReply(['success'=>true,'message'=>$valuation['status']==='valued'?'Stock saved and valued.':'Stock saved; valuation pending. '.$valuation['reason']]);
                    } catch(Throwable $e){ $server->rollback(); error_log('Direct stock save: '.$e->getMessage()); khStockReply(['success'=>false,'message'=>$e instanceof DomainException?$e->getMessage():'Stock save failed. Check server log.'],422); }
                    break;
                case 'deleteStockRecord':
                    khStockReply(['success'=>false,'message'=>'Stock deletion is temporarily disabled pending inventory reversal integration.'],409);
                    break;

            }
        }
    }else{
        if($jsonAction) khStockReply(['success'=>false,'message'=>'Session expired.'],401);
        redirect(back());
    }

?>