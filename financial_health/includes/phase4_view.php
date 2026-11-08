<?php
require_once __DIR__.'/balance_sheet.php';
$dates=khFhDates($bookId);
$selected=(string)request('as_of', $dates[0]??'');
if (!in_array($selected,$dates,true)) $selected=$dates[0]??'';
$report=$selected!==''?khFhSnapshot($bookId,$selected):null;
$checks=$selected!==''?khFhEvidenceChecks($bookId,$selected):[];
$groupNames=['asset'=>'Assets','liability'=>'Liabilities','equity'=>'Equity (recorded)'];
?>
<div class="card shadow-sm mb-3"><div class="card-body">
<h4>Balance Sheet & Reconciliation</h4>
<p class="text-muted">Evidence-based opening snapshot. All amounts in UGX. This is not yet a live, automatically posted balance sheet.</p>
<form class="form-inline" method="get">
<input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>">
<input type="hidden" name="tab" value="balance_sheet">
<label class="mr-2" for="fhAsOf">Snapshot date</label>
<select id="fhAsOf" class="form-control mr-2" name="as_of">
<?php foreach($dates as $date): ?><option value="<?=fhEsc($date)?>" <?=$selected===$date?'selected':''?>><?=fhEsc($date)?></option><?php endforeach;?>
</select>
<button class="btn btn-success" type="submit">View statement</button>
<?php if($report): ?><a class="btn btn-outline-primary ml-2" href="reports/balance_sheet_csv.php?<?=fhEsc(http_build_query(['bsid'=>$bsid,'as_of'=>$selected]))?>">Download CSV</a>
<button type="button" class="btn btn-outline-secondary ml-2" onclick="window.print()">Print</button><?php endif;?>
</form></div></div>
<?php if(!$report): ?>
<div class="alert alert-warning">No opening balance snapshot exists. Enter opening balances first, using one consistent date.</div>
<?php else: ?>
<?php
$gap=$report['gap'];$status=$report['status'];
$verified=$status['estimated']===0 && $status['unverified']===0 && $status['verified']>0;
$balanced=abs($gap)<0.005;
?>
<div class="alert <?=$balanced&&$verified?'alert-success':'alert-warning'?>">
<strong>Statement status: <?=$balanced&&$verified?'Mathematically balanced; evidence marked verified':'Draft / requires reconciliation'?></strong>.
<?=$balanced?'No arithmetic difference in this snapshot.':'The assets, liabilities and recorded equity do not reconcile.'?>
This does not establish completeness or audit assurance.
</div>
<div class="row mb-3">
<?php foreach(['Total assets'=>$report['totals']['asset'],'Total liabilities'=>$report['totals']['liability'],'Recorded equity'=>$report['totals']['equity'],'Unexplained difference'=>$gap] as $label=>$value): ?>
<div class="col-md-3 col-6 mb-2"><div class="card shadow-sm h-100"><div class="card-body"><small class="text-muted"><?=fhEsc($label)?></small><h5><?=fhAmount($value)?></h5></div></div></div>
<?php endforeach; ?>
</div>
<div class="card shadow-sm mb-3"><div class="card-header bg-white"><strong>Statement of financial position as of <?=fhEsc($selected)?></strong></div><div class="table-responsive"><table class="table table-sm mb-0">
<thead><tr><th>Account</th><th>Description</th><th>Evidence</th><th class="text-right">Amount (UGX)</th></tr></thead>
<tbody>
<?php foreach($groupNames as $kind=>$group): ?>
<tr class="table-light"><th colspan="4"><?=fhEsc($group)?></th></tr>
<?php foreach($report['lines'] as $line): if($line['kind']!==$kind)continue; ?>
<tr><td><?=fhEsc($line['label'])?></td><td><?=fhEsc($line['description'])?></td><td><?=fhEsc($line['verification'])?><?= $line['reference']!==''?' · '.fhEsc($line['reference']):''?></td><td class="text-right"><?=fhAmount($line['amount'])?></td></tr>
<?php endforeach; ?>
<tr><th colspan="3">Total <?=fhEsc(strtolower($group))?></th><th class="text-right"><?=fhAmount($report['totals'][$kind])?></th></tr>
<?php endforeach; ?>
<tr class="table-warning"><th colspan="3">Unexplained difference (not automatically equity)</th><th class="text-right"><?=fhAmount($gap)?></th></tr>
</tbody></table></div></div>
<div class="row">
<div class="col-lg-6 mb-3"><div class="card shadow-sm h-100"><div class="card-header bg-white"><strong>Liquidity indicators</strong></div><div class="card-body">
<p>Current assets: <strong><?=fhAmount($report['subtotals']['current_assets'])?></strong></p>
<p>Current liabilities: <strong><?=fhAmount($report['subtotals']['current_liabilities'])?></strong></p>
<p>Working capital: <strong><?=fhAmount($report['subtotals']['current_assets']-$report['subtotals']['current_liabilities'])?></strong></p>
<p>Current ratio: <strong><?=$report['subtotals']['current_liabilities']>0?number_format($report['subtotals']['current_assets']/$report['subtotals']['current_liabilities'],2):'N/A'?></strong></p>
<small class="text-muted">These indicators describe the selected opening snapshot, not today's business performance.</small>
</div></div></div>
<div class="col-lg-6 mb-3"><div class="card shadow-sm h-100"><div class="card-header bg-white"><strong>Evidence & reconciliation</strong></div><div class="card-body">
<p>Verified entries: <strong><?=$status['verified']?></strong> · Estimated: <strong><?=$status['estimated']?></strong> · Unverified: <strong><?=$status['unverified']?></strong></p>
<p>Fixed assets opening snapshot: <strong><?=fhAmount(array_sum(array_column(array_filter($report['lines'],fn($x)=>$x['label']==='Fixed assets (net)'),'amount')))?></strong></p>
<p>Asset register (supporting estimate): <strong><?=fhAmount($checks['asset_register']['amount'])?></strong> (<?=$checks['asset_register']['count']?> assets)</p>
<p>Loans opening snapshot: <strong><?=fhAmount(array_sum(array_column(array_filter($report['lines'],fn($x)=>in_array($x['label'],['Short-term loans','Long-term loans'],true)),'amount')))?></strong></p>
<p>Loan register (supporting estimate): <strong><?=fhAmount($checks['loans']['amount'])?></strong> (<?=$checks['loans']['count']?> loans)</p>
<small class="text-muted">Supporting registers may have different valuation dates or historical opening principal conventions. Differences require review; neither amount is silently added to the snapshot.</small>
</div></div></div>
</div>
<?php
// Detailed supporting records, scoped to the same business and reporting cutoff.
$assetRows=[]; $loanRows=[]; $equityRows=[];
$a=prepared_statements('SELECT name,acquired_on,purchase_cost,accumulated_depreciation FROM cashbook_financial_assets WHERE book_id=? AND (acquired_on IS NULL OR acquired_on<=?) ORDER BY name','is',[$bookId,$selected]);
while($r=$a->fetch_assoc()) $assetRows[]=$r;
$l=prepared_statements('SELECT l.id,l.lender,l.loan_date,l.opening_principal,COALESCE((SELECT SUM(p.principal_amount) FROM cashbook_financial_loan_payments p WHERE p.book_id=l.book_id AND p.loan_id=l.id AND p.paid_on<=?),0) AS repaid FROM cashbook_financial_loans l WHERE l.book_id=? AND (l.loan_date IS NULL OR l.loan_date<=?) ORDER BY l.lender','sis',[$selected,$bookId,$selected]);
while($r=$l->fetch_assoc()) $loanRows[]=$r;
$e=prepared_statements('SELECT entry_date,entry_type,amount,notes FROM cashbook_financial_equity WHERE book_id=? AND entry_date<=? ORDER BY entry_date,id','is',[$bookId,$selected]);
while($r=$e->fetch_assoc()) $equityRows[]=$r;
?>
<div class="card shadow-sm mb-3"><div class="card-header bg-white"><strong>Supporting records entered elsewhere in Financial Health</strong></div>
<div class="card-body"><p class="text-muted">These records are shown for investigation, not added to the opening balance totals. A date entered in an asset, loan or capital register does not automatically create an opening-balance row.</p>
<h6>Assets Register (<?=count($assetRows)?>)</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Asset</th><th>Acquired</th><th class="text-right">Net value (UGX)</th></tr></thead><tbody>
<?php foreach($assetRows as $r): ?><tr><td><?=fhEsc($r['name'])?></td><td><?=fhEsc($r['acquired_on']??'Not dated')?></td><td class="text-right"><?=fhAmount((float)$r['purchase_cost']-(float)$r['accumulated_depreciation'])?></td></tr><?php endforeach; ?>
<?php if(!$assetRows): ?><tr><td colspan="3">No qualifying asset records.</td></tr><?php endif; ?></tbody></table></div>
<h6>Loans Register (<?=count($loanRows)?>)</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Lender</th><th>Loan date</th><th class="text-right">Outstanding principal (UGX)</th></tr></thead><tbody>
<?php foreach($loanRows as $r): ?><tr><td><?=fhEsc($r['lender'])?></td><td><?=fhEsc($r['loan_date']??'Not dated')?></td><td class="text-right"><?=fhAmount((float)$r['opening_principal']-(float)$r['repaid'])?></td></tr><?php endforeach; ?>
<?php if(!$loanRows): ?><tr><td colspan="3">No qualifying loan records.</td></tr><?php endif; ?></tbody></table></div>
<h6>Capital & Drawings Register (<?=count($equityRows)?>)</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Type</th><th class="text-right">Amount (UGX)</th></tr></thead><tbody>
<?php foreach($equityRows as $r): ?><tr><td><?=fhEsc($r['entry_date'])?></td><td><?=fhEsc(str_replace('_',' ',$r['entry_type']))?></td><td class="text-right"><?=fhAmount($r['amount'])?></td></tr><?php endforeach; ?>
<?php if(!$equityRows): ?><tr><td colspan="3">No qualifying capital records.</td></tr><?php endif; ?></tbody></table></div>
</div></div>
<?php
require_once __DIR__.'/capital_link.php';
$linkedCapital=khFhLinkedCapitalAt($bookId,$selected);
?>
<div class="card shadow-sm mb-3"><div class="card-header bg-white"><strong>Owner capital source classification (draft)</strong></div><div class="card-body">
<p>Confirmed personal cash contributions already included in opening cash: <strong><?=fhAmount($linkedCapital)?> UGX</strong>.</p>
<p>Opening equity currently recorded separately: <strong><?=fhAmount($report['totals']['equity'])?> UGX</strong>.</p>
<p>Illustrative unexplained difference <em>if linked capital is not already included in recorded equity</em>:
<strong><?=fhAmount($report['gap']-$linkedCapital)?> UGX</strong>.</p>
<p class="text-muted mb-0">This is a reconciliation preview only. The source cash is counted once. Before accepting the adjusted difference, confirm no opening equity line already includes the same contribution. Draft journals are not posted to live books.</p>
</div></div>
<div class="alert alert-secondary">Owner contributions and drawings entered in Phase 3 are <strong>not</strong> automatically merged into this snapshot, because they may duplicate opening equity or existing cashbook transactions. Current-period movements require a reconciled journal in a subsequent integration phase.</div>
<?php endif; ?>
