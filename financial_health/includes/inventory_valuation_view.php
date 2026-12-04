<?php
require_once __DIR__.'/inventory_valuation.php';
$asOf=(string)($_GET['as_of']??date('Y-m-d'));
try {$report=khFhInventoryValuation($bookId,$asOf);$s=$report['summary'];}
catch(Throwable $e) {$report=null;$error=$e->getMessage();}
?>
<div class="card mt-3"><div class="card-header"><strong>Phase 5K — Inventory valuation (weighted-average, provisional)</strong></div><div class="card-body">
<form method="get" class="form-inline mb-3"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="tab" value="inventory_valuation"><label class="mr-2" for="fhStockDate">As at</label><input id="fhStockDate" class="form-control mr-2" type="date" name="as_of" value="<?=fhEsc($asOf)?>"><button class="btn btn-outline-primary">Review</button></form>
<div class="alert alert-warning">Read-only development report. Only items with complete dated stock movements and verified costs contribute to reliable totals. No journals are created or posted. Stock rows without dated transaction references cannot be reliably included in historical valuations.</div>
<?php if(!$report): ?><div class="alert alert-danger"><?=fhEsc($error)?></div>
<?php else: ?>
<div class="row mb-3"><div class="col-md-3"><div class="border p-3">Items <strong><?=number_format($s['items'])?></strong></div></div><div class="col-md-3"><div class="border p-3">Reliable items <strong><?=number_format($s['reliable_items'])?></strong></div></div><div class="col-md-3"><div class="border p-3">Known inventory value <strong>UGX <?=fhAmount($s['known_value'])?></strong></div></div><div class="col-md-3"><div class="border p-3">Known sales issue cost <strong>UGX <?=fhAmount($s['known_cogs'])?></strong></div></div></div>
<?php if($s['uncertain_items'] || $s['unknown_stock_rows']): ?><div class="alert alert-info"><?=number_format($s['uncertain_items'])?> item(s) have incomplete valuation; <?=number_format($s['unknown_stock_rows'])?> undated stock movement(s) excluded. Do not interpret totals as the full business inventory or COGS.</div><?php endif; ?>
<div class="table-responsive"><table class="table table-sm table-bordered table-striped"><thead><tr><th>Item</th><th class="text-right">Quantity</th><th class="text-right">Average cost (UGX)</th><th class="text-right">Inventory value (UGX)</th><th class="text-right">Sales issue cost (UGX)</th><th>Status / investigation</th></tr></thead><tbody>
<?php foreach($report['rows'] as $r): ?><tr><td><?=fhEsc($r['name'])?> <small class="text-muted"><?=fhEsc($r['units'])?></small></td><td class="text-right"><?=fhAmount($r['qty'])?></td><td class="text-right"><?= $r['reliable']?fhAmount($r['avg']):'—' ?></td><td class="text-right"><?= $r['reliable']?fhAmount($r['value']):'—' ?></td><td class="text-right"><?= $r['reliable']?fhAmount($r['cogs']):'—' ?></td><td><?php if($r['reliable']): ?><span class="text-success">Calculated</span><?php else: ?><span class="text-warning">Needs reconciliation</span><ul class="mb-0 pl-3"><?php foreach($r['warnings'] as $w): ?><li><?=fhEsc($w)?></li><?php endforeach;?></ul><?php endif;?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p class="small text-muted">Weighted average is recomputed for each dated stock-in and stock-out. Stock-out cost is attributed to sales only when the linked source transaction is cash_sale or credit_sale. Non-sale movements and unknown costs are flagged. Returns, opening stock, and corrections require additional source mappings before posting accounting journals.</p>
<?php endif;?></div></div>
