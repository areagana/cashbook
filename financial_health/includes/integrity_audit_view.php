<?php
/** Read-only book-scoped reconciliation audit. Does not create or post journals. */
require_once __DIR__.'/posted_statements.php';
require_once __DIR__.'/opening_posting.php';
$asOf = (string)request('as_of', date('Y-m-d'));
try { $statement = khFhPostedStatement($bookId, $asOf); }
catch (InvalidArgumentException $e) { $asOf=date('Y-m-d'); $statement=khFhPostedStatement($bookId,$asOf); }
$types=[];
$r=prepared_statements("SELECT t.type,COUNT(*) total, SUM(CASE WHEN sl.id IS NULL THEN 1 ELSE 0 END) unlinked FROM cashbook_transactions t LEFT JOIN cashbook_financial_source_links sl ON sl.book_id=t.book_id AND sl.source_type='cashbook_transaction' AND sl.source_id=t.id WHERE t.book_id=? AND DATE(t.created_at)<=? GROUP BY t.type ORDER BY unlinked DESC,t.type",'is',[$bookId,$asOf]);
while($v=$r->fetch_assoc()) $types[]=$v;
$opening=[];
$r=prepared_statements("SELECT o.id,o.as_of_date,o.description,o.amount,sl.classification,sl.journal_entry_id,e.status AS journal_status, COALESCE((SELECT SUM(l.debit) FROM cashbook_financial_entry_lines l WHERE l.entry_id=e.id AND l.book_id=e.book_id),0) AS debits,COALESCE((SELECT SUM(l.credit) FROM cashbook_financial_entry_lines l WHERE l.entry_id=e.id AND l.book_id=e.book_id),0) AS credits FROM cashbook_financial_opening_items o LEFT JOIN cashbook_financial_source_links sl ON sl.book_id=o.book_id AND sl.source_type='opening_cash' AND sl.source_id=o.id LEFT JOIN cashbook_financial_entries e ON e.id=sl.journal_entry_id AND e.book_id=o.book_id WHERE o.book_id=? AND o.category='cash' AND o.as_of_date<=? ORDER BY o.as_of_date,o.id",'is',[$bookId,$asOf]);
while($v=$r->fetch_assoc()) $opening[]=$v;
$posted=0;$draft=0;$unlinked=0;
foreach($opening as $o){ if($o['journal_status']==='posted')$posted++;elseif($o['journal_status']==='draft')$draft++;else $unlinked++; }
?>
<div class="alert alert-info"><strong>Read-only reconciliation.</strong> This audit never creates balancing entries or changes cashbook records. A linked draft is not included in posted financial statements. Reconcile sources before posting.</div>
<form class="form-inline mb-3" method="get"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="tab" value="integrity_audit"><label class="mr-2" for="fhAuditDate">As at</label><input id="fhAuditDate" class="form-control mr-2" type="date" name="as_of" value="<?=fhEsc($asOf)?>"><button class="btn btn-outline-primary">Review</button></form>
<div class="row mb-3"><div class="col-md-4"><div class="card"><div class="card-body"><small>Transactions without active journal link</small><h3><?=number_format($statement['coverage']['unlinked'])?></h3><small>Out of <?=number_format($statement['coverage']['total'])?> transactions through report date</small></div></div></div><div class="col-md-4"><div class="card"><div class="card-body"><small>Opening cash links posted</small><h3><?=number_format($posted)?></h3><small><?=number_format($draft)?> draft · <?=number_format($unlinked)?> missing/inactive</small></div></div></div><div class="col-md-4"><div class="card"><div class="card-body"><small>Posted trial balance difference (UGX)</small><h3><?=fhAmount($statement['difference'])?></h3><small>Balance alone does not prove completeness</small></div></div></div></div>
<div class="card mb-3"><div class="card-header"><strong>Unlinked transactions by source type</strong></div><div class="table-responsive"><table class="table table-sm table-striped mb-0"><thead><tr><th>Type</th><th class="text-right">All</th><th class="text-right">Unlinked</th><th>Review priority</th></tr></thead><tbody>
<?php foreach($types as $t): $type=(string)$t['type'];$needs=(int)$t['unlinked'];$label=in_array($type,['invoice_edit','invoice_return','invoice_payment','invoice'],true)?'Invoice source: verify duplication and signed adjustment':(in_array($type,['cash_sale','credit_sale','payment','cash_purchase','creditorPayment','expense','purchase','borrowing'],true)?'Check original transaction and ledger before journal backfill':'Classification required'); ?>
<tr><td><?=fhEsc($type)?></td><td class="text-right"><?=(int)$t['total']?></td><td class="text-right"><?=$needs?></td><td><small><?=fhEsc($needs?$label:'All linked')?></small></td></tr><?php endforeach; ?><?php if(!$types):?><tr><td colspan="4">No transactions found.</td></tr><?php endif;?></tbody></table></div></div>
<div class="card mb-3"><div class="card-header"><strong>Opening cash and capital journal reconciliation</strong></div><div class="table-responsive"><table class="table table-sm table-striped mb-0"><thead><tr><th>Opening item</th><th>Date</th><th>Details</th><th class="text-right">UGX</th><th>Classification</th><th>Journal</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($opening as $o):?><tr><td>#<?=(int)$o['id']?></td><td><?=fhEsc($o['as_of_date'])?></td><td><?=fhEsc($o['description'])?></td><td class="text-right"><?=fhAmount($o['amount'])?></td><td><?=fhEsc($o['classification']??'Not linked')?></td><td><?= $o['journal_entry_id']?'#'.(int)$o['journal_entry_id']:'—' ?></td><td><?=fhEsc($o['journal_status']??'Not posted')?></td><td><?php $ready=false;$reason=''; if($o['journal_status']==='draft' && $o['journal_entry_id']) {try{khFhCheckOpeningCapital($bookId,(int)$o['id'],(int)$o['journal_entry_id']);$ready=true;}catch(Throwable $x){$reason=$x->getMessage();}} ?><?php if($ready):?><form method="post" action="includes/opening_posting_action.php" onsubmit="return confirm('Post this verified opening capital journal? Posting is immutable.')"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>"><input type="hidden" name="opening_id" value="<?=(int)$o['id']?>"><input type="hidden" name="entry_id" value="<?=(int)$o['journal_entry_id']?>"><button class="btn btn-sm btn-outline-success">Post verified</button></form><?php else:?><small><?=fhEsc($reason?:'No action')?></small><?php endif;?></td></tr><?php endforeach;?><?php if(!$opening):?><tr><td colspan="8">No opening cash items through this date.</td></tr><?php endif;?></tbody></table></div></div>
<div class="card mb-3"><div class="card-header"><strong>Unusual posted account balances</strong></div><div class="card-body"><?php if(!$statement['warnings']):?><p class="text-muted mb-0">No warnings identified by current rules. This does not certify the statements.</p><?php else:?><?php foreach($statement['warnings'] as $w):?><div class="alert alert-warning py-2 mb-2"><strong><?=fhEsc($w['account'])?>:</strong> <?=fhEsc($w['message'])?></div><?php endforeach;?><?php endif;?></div></div>
<div class="alert alert-secondary"><strong>Reconciliation order:</strong> Confirm opening cash against owner capital and the existing opening source link; match creditor payments to obligations; reconcile inventory purchases to stock valuation and cost of goods sold; then review historical unlinked transaction types. Do not post the same opening contribution or invoice twice.</div>

<?php
require_once __DIR__.'/historical_cashin.php';
$unlinkedDetail=[];
$r=prepared_statements("SELECT t.id,t.created_at,t.type,t.details,t.credit_amount,t.debit_amount FROM cashbook_transactions t LEFT JOIN cashbook_financial_source_links sl ON sl.book_id=t.book_id AND sl.source_type='cashbook_transaction' AND sl.source_id=t.id WHERE t.book_id=? AND DATE(t.created_at)<=? AND sl.id IS NULL ORDER BY t.id DESC LIMIT 200",'is',[$bookId,$asOf]);
while($row=$r->fetch_assoc())$unlinkedDetail[]=$row;
?>
<div class="card mb-3"><div class="card-header"><strong>Historical transactions requiring source review (latest 200)</strong></div>
<div class="card-body"><p class="text-muted mb-0">Review the transaction and proposed accounting before creating a draft. Invoice-linked records require source reconciliation and cannot be drafted here.</p></div>
<?php $bulk=$_SESSION['kh_fh_bulk_result']??null; if(is_array($bulk)&&($bulk['book']??0)===$bookId): unset($_SESSION['kh_fh_bulk_result']); $summary=array_count_values(array_column($bulk['rows'],'status')); ?>
<div class="card-body"><strong>Bulk results:</strong> <?= (int)($summary['Created']??0) ?> created · <?= (int)($summary['Skipped']??0) ?> skipped · <?= (int)($summary['Failed']??0) ?> failed
<details><summary>View individual results</summary><?php foreach($bulk['rows'] as $br):?><div>#<?= (int)$br['id'] ?> — <?=fhEsc($br['status'].' — '.$br['reason'])?></div><?php endforeach;?></details></div><?php endif;?>
<?php if($canEdit):?><form id="fhBulkForm" method="post" action="includes/historical_bulk_action.php" class="card-body py-2"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>"><input type="hidden" name="as_of" value="<?=fhEsc($asOf)?>"><label><input type="checkbox" name="trusted" value="1" required> I have reviewed and trust the selected sources.</label> <button id="fhBulkSubmit" class="btn btn-sm btn-success" disabled>Create verified drafts (<span id="fhBulkCount">0</span>)</button><small class="d-block text-muted">Each selected source is rechecked independently. No automatic posting.</small></form><?php endif;?>
<div class="table-responsive"><table class="table table-sm table-striped mb-0"><thead><tr><th><input type="checkbox" id="fhBulkAll" aria-label="Select all eligible"></th><th>Transaction</th><th>Date</th><th>Type</th><th>Details</th><th class="text-right">Credit</th><th class="text-right">Debit</th><th>Action</th></tr></thead><tbody>
<?php foreach($unlinkedDetail as $u): $eligible=false;$why='';if($canEdit){try{khFhHistoricalCashinEligibility($bookId,(int)$u['id']);$eligible=true;}catch(DomainException $e){$why=$e->getMessage();}catch(Throwable $e){$why='Source check unavailable';}} ?>
<tr><td><input type="checkbox" class="fhBulkItem" form="fhBulkForm" name="transaction_ids[]" value="<?=(int)$u['id']?>" <?=$eligible?'':'disabled'?> aria-label="Select transaction <?=(int)$u['id']?>"></td><td>#<?=(int)$u['id']?></td><td><?=fhEsc($u['created_at'])?></td><td><?=fhEsc($u['type'])?></td><td><?=fhEsc($u['details'])?></td><td class="text-right"><?=fhAmount($u['credit_amount'])?></td><td class="text-right"><?=fhAmount($u['debit_amount'])?></td><td><button type="button" class="btn btn-sm btn-outline-primary kh-fh-review" data-transaction="<?=(int)$u['id']?>">Verify source</button><?php if($why):?><small class="d-block text-muted"><?=fhEsc($why)?></small><?php endif;?></td></tr>
<?php endforeach; ?><?php if(!$unlinkedDetail):?><tr><td colspan="8">No unlinked records through this date.</td></tr><?php endif;?></tbody></table></div></div>
<div class="modal fade" id="khFhSourceReview" tabindex="-1" role="dialog" aria-labelledby="khFhSourceReviewTitle" aria-hidden="true">
 <div class="modal-dialog modal-dialog-scrollable modal-lg" role="document" style="margin-right:0;margin-top:0;margin-bottom:0;max-width:min(680px,100%);height:100vh">
  <div class="modal-content" style="height:100vh;border-radius:0">
   <div class="modal-header"><h5 class="modal-title" id="khFhSourceReviewTitle">Verify transaction</h5><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
   <div class="modal-body" id="khFhReviewBody"><p>Loading source records...</p></div>
   <div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button><form method="post" action="includes/historical_cashin_action.php" id="khFhReviewForm" style="display:none" onsubmit="return confirm('Create a DRAFT journal only? It will not be posted automatically.');"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>"><input type="hidden" name="transaction_id" id="khFhReviewId"><button class="btn btn-primary" type="submit">Create verified draft</button></form></div>
  </div>
 </div>
</div>
<script>
(function(){
 var modal=document.getElementById('khFhSourceReview'); if(!modal)return;
 var body=document.getElementById('khFhReviewBody'), form=document.getElementById('khFhReviewForm');
 function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
 function row(label,value){return '<tr><th style="width:42%">'+esc(label)+'</th><td>'+esc(value)+'</td></tr>';}
 document.querySelectorAll('.kh-fh-review').forEach(function(button){button.addEventListener('click',function(){
  var id=button.getAttribute('data-transaction');form.style.display='none';body.textContent='Loading source records...';
  if(window.jQuery && jQuery.fn.modal)jQuery(modal).modal('show');else {modal.style.display='block';modal.classList.add('show');}
  var url='includes/historical_source_review.php?bsid='+encodeURIComponent(<?=json_encode($bsid)?>)+'&transaction_id='+encodeURIComponent(id);
  fetch(url,{credentials:'same-origin',headers:{'Accept':'application/json'}}).then(function(r){if(!r.ok)throw Error('HTTP '+r.status);return r.json();}).then(function(d){
   if(!d.success)throw Error(d.message||'Source review failed');
   var t=d.transaction;
   var html='<h6>Original transaction</h6><table class="table table-sm table-bordered">'+row('Transaction', '#'+t.id)+row('Date',t.created_at)+row('Type',t.type)+row('Details',t.details)+row('Cash in',t.credit_amount)+row('Debit / receivable',t.debit_amount)+row('Customer ID',t.customer_id||'Not assigned')+row('Invoice ID',t.invoice_id||'None')+row('Receipt count',d.receipts.count)+row('Receipt total',d.receipts.total)+row('Customer ledger entries',d.customer_ledger.count)+row('Ledger debit total',d.customer_ledger.debit)+row('Ledger credit total',d.customer_ledger.credit)+'</table>';
   html+='<h6>Accounting source check</h6><p><strong>Status:</strong> '+esc(d.status)+'</p>';
   if(d.existing_journals.length){html+='<p>Existing journals: '+d.existing_journals.map(function(j){return esc('#'+j.id+' ('+j.status+')');}).join(', ')+'</p>';}
   if(d.invoice){html+='<div class="alert alert-warning">Invoice-linked source: '+esc(d.invoice)+' — reconcile invoice, payments and customer ledger before creating a journal.</div>';}
   if(d.proposed){html+='<h6>Proposed draft (not posted)</h6><table class="table table-sm"><thead><tr><th>Account</th><th>Debit</th><th>Credit</th></tr></thead><tbody>'+d.proposed.map(function(l){return '<tr><td>'+esc(l.account)+'</td><td>'+esc(l.debit)+'</td><td>'+esc(l.credit)+'</td></tr>';}).join('')+'</tbody></table>';}
   if(d.reason)html+='<div class="alert alert-secondary">'+esc(d.reason)+'</div>';
   body.innerHTML=html;
   if(d.eligible){document.getElementById('khFhReviewId').value=t.id;form.style.display='block';}
  }).catch(function(e){body.textContent='Unable to verify transaction: '+e.message;});
 });});
 modal.querySelectorAll('[data-dismiss="modal"]').forEach(function(el){el.addEventListener('click',function(){if(!(window.jQuery&&jQuery.fn.modal)){modal.style.display='none';modal.classList.remove('show');}});});
})();
</script>

<script>(function(){const f=document.getElementById('fhBulkForm');if(!f)return;const a=document.getElementById('fhBulkAll'),items=Array.from(document.querySelectorAll('.fhBulkItem:not(:disabled)')),b=document.getElementById('fhBulkSubmit');function sync(){const n=items.filter(x=>x.checked).length;document.getElementById('fhBulkCount').textContent=n;b.disabled=!n;a.checked=n>0&&n===items.length;a.indeterminate=n>0&&n<items.length;}a.disabled=!items.length;a.addEventListener('change',()=>{items.forEach(x=>x.checked=a.checked);sync();});items.forEach(x=>x.addEventListener('change',sync));f.addEventListener('submit',e=>{if(!confirm('Create draft journals for selected reviewed sources? Nothing will be posted.')){e.preventDefault();return;}b.disabled=true;});sync();})();</script>
