<?php
$isEquity=$tab==='equity';
$table=$isEquity?'cashbook_financial_equity':'cashbook_financial_opening_items';
$rows=[];
if(khFhTableExists($table)) {
 $r=prepared_statements("SELECT * FROM `$table` WHERE book_id=? ORDER BY id DESC",'i',[$bookId]);
 while($x=$r->fetch_assoc())$rows[]=$x;
}
$categories=['cash'=>'Cash','bank'=>'Bank/mobile money','inventory'=>'Inventory','receivables'=>'Receivables','fixed_assets'=>'Fixed assets','other_assets'=>'Other assets','supplier_payables'=>'Supplier payables','short_term_loans'=>'Short-term loans','long_term_loans'=>'Long-term loans','accrued_expenses'=>'Accrued expenses','other_liabilities'=>'Other liabilities','other_equity'=>'Other equity'];
$types=['capital_contribution'=>'Capital contribution','owner_drawings'=>'Owner drawings','opening_capital'=>'Opening capital','opening_retained_earnings'=>'Opening retained earnings'];
$capital=0;$drawings=0;$assetsTotal=0;$liabilitiesTotal=0;$otherEquity=0;$statuses=['verified'=>0,'estimated'=>0,'unverified'=>0];$dates=[];
foreach($rows as $x) {
 $v=(float)$x['amount'];
 if($isEquity){if($x['entry_type']==='owner_drawings')$drawings+=$v;else $capital+=$v;}
 else {
  $dates[$x['as_of_date']]=true;
  if(in_array($x['category'],['cash','bank','inventory','receivables','fixed_assets','other_assets'],true))$assetsTotal+=$v;
  elseif($x['category']==='other_equity')$otherEquity+=$v;
  else $liabilitiesTotal+=$v;
  if(isset($statuses[$x['verification_status']]))$statuses[$x['verification_status']]++;
 }
}
?>
<div class="alert alert-warning">These records are <strong>supporting schedules only</strong>. They do not automatically post cash movements or accounting journals. Check for entries already present in KashHub before entering them here.</div>
<?php if($isEquity): ?>
<div class="row mb-3"><div class="col-md-4"><div class="card"><div class="card-body">Capital and opening earnings<h4><?=fhAmount($capital)?></h4></div></div></div><div class="col-md-4"><div class="card"><div class="card-body">Drawings<h4><?=fhAmount($drawings)?></h4></div></div></div><div class="col-md-4"><div class="card"><div class="card-body">Net recorded movements<h4><?=fhAmount($capital-$drawings)?></h4></div></div></div></div>
<?php else: ?>
<div class="row mb-3"><?php foreach(['Assets'=>$assetsTotal,'Liabilities'=>$liabilitiesTotal,'Other equity'=>$otherEquity,'Unexplained difference'=>$assetsTotal-$liabilitiesTotal-$otherEquity] as $label=>$value): ?><div class="col-md-3 col-6 mb-2"><div class="card"><div class="card-body"><small><?=fhEsc($label)?></small><h5><?=fhAmount($value)?></h5></div></div></div><?php endforeach;?></div>
<div class="alert alert-info">Evidence: <?=$statuses['verified']?> verified; <?=$statuses['estimated']?> estimated; <?=$statuses['unverified']?> unverified. <?php if(count($dates)>1): ?><strong>Warning: multiple opening dates are present; totals above mix dates and must not be interpreted as a single balance sheet.</strong><?php endif;?> Unexplained difference is not automatically owner's capital.</div>
<?php endif;?>
<div class="card shadow-sm"><div class="card-header bg-white d-flex justify-content-between"><strong><?=$isEquity?'Owner Capital & Drawings':'Opening Balance Register'?></strong><button class="btn btn-success btn-sm" onclick="fhP3Open({})">Add Record</button></div><div class="table-responsive"><table class="table table-sm table-hover"><thead><tr><th>Date</th><th>Type</th><?php if(!$isEquity):?><th>Description</th><?php endif;?><th class="text-right">Amount (UGX)</th><th>Notes / Evidence</th><th>Actions</th></tr></thead><tbody>
<?php foreach($rows as $x): ?><tr><td><?=fhEsc($x[$isEquity?'entry_date':'as_of_date'])?></td><td><?=fhEsc($isEquity?($types[$x['entry_type']]??$x['entry_type']):($categories[$x['category']]??$x['category']))?></td><?php if(!$isEquity):?><td><?=fhEsc($x['description'])?></td><?php endif;?><td class="text-right"><?=fhAmount($x['amount'])?></td><td><?=fhEsc($isEquity?$x['notes']:$x['verification_status'].' · '.$x['evidence_reference'])?></td><td><button class="btn btn-sm btn-outline-primary" onclick='fhP3Open(<?=json_encode($x,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button> <button class="btn btn-sm btn-outline-danger" onclick="fhP3Delete(<?=$x['id']?>)">Delete</button></td></tr><?php endforeach;?>
<?php if(!$rows): ?><tr><td colspan="6" class="text-center p-4 text-muted">No records yet.</td></tr><?php endif;?></tbody></table></div></div>
<script>
(function(){
 const tab=<?=json_encode($tab)?>;
 const types=<?=json_encode($types)?>;
 const categories=<?=json_encode($categories)?>;
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const field=(label,name,type,value,extra='')=>`<div class="form-group"><label>${label}</label><input class="form-control" name="${name}" type="${type}" value="${esc(value)}" ${extra}></div>`;
 const select=(label,name,opts,val)=>`<div class="form-group"><label>${label}</label><select class="form-control" name="${name}">${Object.entries(opts).map(([k,v])=>`<option value="${esc(k)}" ${val===k?'selected':''}>${esc(v)}</option>`).join('')}</select></div>`;
 window.fhP3Open=(data)=>{
  document.getElementById('fhTitle').textContent=tab==='equity'?'Capital & Drawings':'Opening Balance';
  document.getElementById('fhForm').action='includes/phase3_actions.php';
  document.getElementById('fhTab').value=tab;document.getElementById('fhAction').value='save';document.getElementById('fhId').value=data.id||'';
  let h='';
  if(tab==='equity'){
   h+=field('Date','entry_date','date',data.entry_date||'<?=date('Y-m-d')?>','required');
   h+=select('Type','entry_type',types,data.entry_type);
  }else{
   h+=field('Opening date','as_of_date','date',data.as_of_date||'<?=date('Y-m-d')?>','required');
   h+=select('Category','category',categories,data.category);
   h+=field('Description','description','text',data.description,'required maxlength="180"');
   h+=select('Verification','verification_status',{unverified:'Unverified',estimated:'Estimated',verified:'Verified'},data.verification_status);
   h+=field('Evidence reference','evidence_reference','text',data.evidence_reference,'maxlength="255"');
  }
  h+=field('Amount (UGX)','amount','number',data.amount??0,'required min="0.01" step="0.01"');
  h+=`<div class="form-group"><label>Notes</label><textarea class="form-control" name="notes" rows="3">${esc(data.notes)}</textarea></div>`;
  document.getElementById('fhFields').innerHTML=h;
  document.getElementById('fhShade').classList.add('open');document.getElementById('fhSlide').classList.add('open');
 };
 window.fhP3Delete=id=>{
  if(!confirm('Delete this record? This will be audited.'))return;
  document.getElementById('fhDeleteForm').action='includes/phase3_actions.php';
  document.getElementById('fhDelTab').value=tab;document.getElementById('fhDelId').value=id;
  document.getElementById('fhDeleteForm').submit();
 };
})();
</script>
