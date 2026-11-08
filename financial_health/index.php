<?php
    require_once __DIR__.'/includes/bootstrap.php';
    require_once __DIR__.'/includes/overview.php';
    $tab=(string)request('tab','overview');
    if (!in_array($tab,['overview','assets','loans','equity','opening','balance_sheet','capital_links','transactions','reconciliation','posted_statements','integrity_audit'],true)) $tab='overview';
    $counts=khFhOverview($bookId);
    $assets=[]; $loans=[];

    if (khFhTableExists('cashbook_financial_assets')) {
    $r=prepared_statements('SELECT * FROM cashbook_financial_assets WHERE book_id=? ORDER BY id DESC','i',[$bookId]);
    while($row=$r->fetch_assoc()) $assets[]=$row;
    }

    if (khFhTableExists('cashbook_financial_loans') && khFhTableExists('cashbook_financial_loan_payments')) {
    $r=prepared_statements('SELECT l.*, COALESCE(p.paid,0) AS principal_paid, COALESCE(p.interest_paid,0) AS interest_paid FROM cashbook_financial_loans l LEFT JOIN (SELECT loan_id,book_id,SUM(principal_amount) paid,SUM(interest_amount) interest_paid FROM cashbook_financial_loan_payments WHERE book_id=? GROUP BY loan_id,book_id) p ON p.loan_id=l.id AND p.book_id=l.book_id WHERE l.book_id=? ORDER BY l.id DESC','ii',[$bookId,$bookId]);
    while($row=$r->fetch_assoc()) $loans[]=$row;
    }
    pageHeader('Financial Health');
?>
<style>
    .fh-card{border:0;border-radius:9px}.fh-slide{position:fixed;top:0;right:0;width:min(100%,480px);height:100vh;z-index:2005;background:#fff;box-shadow:-6px 0 24px #0003;transform:translateX(110%);transition:transform .22s;overflow:auto}
    .fh-slide.open{transform:translateX(0)}.fh-shade{position:fixed;inset:0;background:#0007;z-index:2004;display:none}.fh-shade.open{display:block}
    .fh-slide .fh-body{padding:20px}.fh-slide .fh-head{padding:18px 20px;border-bottom:1px solid #eee;display:flex;justify-content:space-between;align-items:center}
    .fh-stat{font-size:1.4rem;font-weight:700}
</style>
<div class="container-fluid px-2 px-md-3">
 <div class="row mx-0"><div class="col p-2"><a href="../books/?bkid=<?=urlencode($bsid)?>">Books</a> <i class="fa fa-angle-right mx-1"></i> Financial Health</div></div>
 <div class="card shadow-sm border-0"><div class="card-body">
  <h3><i class="fa fa-heartbeat text-success"></i> FINANCIAL HEALTH</h3>
  <small class="text-muted"><?=fhEsc($book->name)?> · Financial data registration and reconciliation</small>
 </div></div>
 <?php sessionMessage(); ?>
 <div class="my-3">
 <?php foreach(['overview'=>'Overview','assets'=>'Assets Register','loans'=>'Loans & Repayments','equity'=>'Capital & Drawings','opening'=>'Opening Balances','balance_sheet'=>'Balance Sheet','capital_links'=>'Cash Capital Links','transactions'=>'Transaction Review','reconciliation'=>'Reconciliation & Posting','posted_statements'=>'Posted Statements','integrity_audit'=>'Integrity Audit'] as $key=>$label): ?>
 <a class="btn mb-1 <?= $tab===$key?'btn-success':'btn-outline-secondary'?>" href="?<?=fhEsc(http_build_query(['bsid'=>$bsid,'tab'=>$key]))?>"><?=fhEsc($label)?></a>
 <?php endforeach; ?>
 </div>
 <div class="alert alert-info">These are <strong>unreconciled management records</strong>. Loan repayments entered here do not move cash automatically, and assets are not yet posted to the accounting journal. Do not use these figures as a finalized balance sheet.</div>
 <?php if($tab==='overview'): ?>
 <div class="row">
 <?php foreach($counts as $name=>$count): ?>
 <div class="col-md-3 col-6 mb-3"><div class="card shadow-sm fh-card"><div class="card-body"><small class="text-muted text-uppercase"><?=fhEsc($name)?></small><div class="fh-stat"><?=$count===null?'—':number_format($count)?></div><small class="text-muted"><?=$count===null?'Table not installed':'Records in selected book'?></small></div></div></div>
 <?php endforeach; ?>
 </div>
 <div class="card"><div class="card-body"><h5>What to do next</h5><p>Register each asset at purchase cost, confirm depreciation, then record each loan and its repayments. Reconcile these against the original cashbook transactions before posting financial statements.</p></div></div>
 <?php elseif($tab==='integrity_audit'): ?>
<?php require __DIR__.'/includes/integrity_audit_view.php'; ?>
<?php elseif($tab==='posted_statements'): ?>
<?php require __DIR__.'/includes/posted_statements_view.php'; ?>
<?php elseif($tab==='reconciliation'): ?>
<?php require __DIR__.'/includes/reconciliation_view.php'; ?>
<?php elseif($tab==='transactions'): ?>
<?php require __DIR__.'/includes/transaction_review_view.php'; ?>
<?php elseif($tab==='capital_links'): ?>
<?php require __DIR__.'/includes/capital_link_view.php'; ?>
<?php elseif($tab==='balance_sheet'): ?>
<?php require __DIR__.'/includes/phase4_view.php'; ?>
<?php elseif($tab==='equity' || $tab==='opening'): ?>
<?php require __DIR__.'/includes/phase3_view.php'; ?>
<?php elseif($tab==='assets'): ?>

 <div class="card shadow-sm fh-card">
    <div class="card-header bg-white d-flex justify-content-between align-items-center"><strong>Assets Register</strong><button class="btn btn-success btn-sm" onclick="fhOpen('asset',{})"><i class="fa fa-plus"></i> Add Asset</button></div>
 <div class="table-responsive">
    <table class="table table-hover table-sm mb-0">
        <thead>
            <tr>
                <th>Asset</th>
                <th>Acquired</th>
                <th>Funding</th>
                <th class="text-right">Cost (UGX)</th>
                <th class="text-right">Depreciation</th>
                <th class="text-right">Net value</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach($assets as $a): ?>
                <tr>
                    <td><?=fhEsc($a['name'])?></td>
                    <td><?=fhEsc($a['acquired_on'])?></td>
                    <td><?=fhEsc($a['funding_source'])?></td>
                    <td class="text-right"><?=fhAmount($a['purchase_cost'])?></td>
                    <td class="text-right"><?=fhAmount($a['accumulated_depreciation'])?></td>
                    <td class="text-right"><?=fhAmount((float)$a['purchase_cost']-(float)$a['accumulated_depreciation'])?></td>
                    <td>
                        <button class="btn btn-sm btn-outline-primary" onclick='fhOpen("asset",<?=json_encode($a,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button>
                        <button class="btn btn-sm btn-outline-danger" onclick="fhDelete('assets',<?=$a['id']?>)">Delete</button>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if(!$assets): ?>
                <tr>
                    <td colspan="7" class="text-center text-muted p-4">No assets registered.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
</div>
 <?php foreach($loans as $l): ?>
    <tr>
        <td><?=fhEsc($l['lender'])?></td>
        <td><?=fhEsc($l['loan_date'])?></td>
        <td class="text-right"><?=fhAmount($l['principal'])?></td>
        <td class="text-right"><?=fhAmount($l['opening_principal'])?></td>
        <td class="text-right"><?=fhAmount($l['principal_paid'])?></td>
        <td class="text-right"><?=fhAmount((float)$l['opening_principal']-(float)$l['principal_paid'])?></td>
        <td>
            <button class="btn btn-sm btn-outline-primary" onclick='fhOpen("loan",<?=json_encode($l,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button>
            <button class="btn btn-sm btn-outline-success" onclick="fhOpen('repay',{id:<?=$l['id']?>,lender:<?=json_encode($l['lender'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>})">Repay</button>
            <button class="btn btn-sm btn-outline-danger" onclick="fhDelete('loans',<?=$l['id']?>)">Delete</button>
        </td>
    </tr>
<?php endforeach; ?>
 <?php if(!$loans): ?>
    <tr>
        <td colspan="7" class="text-center text-muted p-4">No loans registered.</td>
    </tr>
 <?php endif; ?>
 </tbody>
</table>
</div>
</div>
 <?php endif; ?>
</div>
<div id="fhShade" class="fh-shade" onclick="fhClose()"></div>
<div id="fhSlide" class="fh-slide" role="dialog" aria-modal="true" aria-labelledby="fhTitle">
    <div class="fh-head"><strong id="fhTitle">Record</strong>
        <button type="button" class="btn btn-light" onclick="fhClose()" aria-label="Close">&times;</button>
    </div>
    <div class="fh-body">
        <form method="post" action="includes/actions.php" id="fhForm">
            <input type="hidden" name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>"><input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>">
            <input type="hidden" name="tab" id="fhTab"><input type="hidden" name="action" id="fhAction"><input type="hidden" name="id" id="fhId">
            <div id="fhFields"></div><button type="submit" class="btn btn-success btn-block mt-3">Save Record</button><button type="button" class="btn btn-outline-secondary btn-block" onclick="fhClose()">Cancel</button>
        </form>
    </div>
</div>
<form id="fhDeleteForm" method="post" action="includes/actions.php" hidden>
    <input name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>">
    <input name="bsid" value="<?=fhEsc($bsid)?>">
    <input name="tab" id="fhDelTab">
    <input name="action" value="delete">
    <input name="id" id="fhDelId">
</form>
<script>
    (function(){
    const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const field=(label,name,type,value,extra='')=>`<div class="form-group"><label>${label}</label><input class="form-control" name="${name}" type="${type}" value="${esc(value)}" ${extra}></div>`;
    const area=(label,name,value)=>`<div class="form-group"><label>${label}</label><textarea class="form-control" name="${name}" rows="3">${esc(value)}</textarea></div>`;
    window.fhOpen=(kind,data)=>{
    data=data||{};

    const asset=kind==='asset',repay=kind==='repay';
    document.getElementById('fhTitle').textContent=repay?'Record repayment: '+(data.lender||''):asset?(data.id?'Edit Asset':'Add Asset'):(data.id?'Edit Loan':'Add Loan');
    document.getElementById('fhTab').value=asset?'assets':'loans';
    document.getElementById('fhAction').value=repay?'repay':'save';
    document.getElementById('fhId').value=data.id||'';
    let html='';

    if(asset){
        html+=field('Asset name','name','text',data.name,'required maxlength="180"');
        html+=field('Acquisition date','acquired_on','date',data.acquired_on);
        html+=field('Purchase cost (UGX)','purchase_cost','number',data.purchase_cost??0,'required min="0" step="0.01"');
        html+=field('Accumulated depreciation (UGX)','accumulated_depreciation','number',data.accumulated_depreciation??0,'required min="0" step="0.01"');
        html+=`<div class="form-group"><label>Funding source</label><select class="form-control" name="funding_source">${['unknown','loan','owner','business','mixed'].map(x=>`<option value="${x}" ${data.funding_source===x?'selected':''}>${x}</option>`).join('')}</select></div>`;
    }else if(repay){
        html+=field('Payment date','paid_on','date',new Date().toISOString().slice(0,10),'required');
        html+=field('Principal paid (UGX)','principal_amount','number',0,'required min="0" step="0.01"');
        html+=field('Interest paid (UGX)','interest_amount','number',0,'required min="0" step="0.01"');
        html+=field('Fees paid (UGX)','fees_amount','number',0,'required min="0" step="0.01"');
    }else{
        html+=field('Lender','lender','text',data.lender,'required maxlength="180"');
        html+=field('Original principal (UGX)','principal','number',data.principal??0,'required min="0" step="0.01"');
        html+=field('Opening outstanding principal (UGX)','opening_principal','number',data.opening_principal??0,'required min="0" step="0.01"');
        html+=field('Loan date','loan_date','date',data.loan_date);
        html+=field('Due date','due_date','date',data.due_date);
    }
        html+=area('Notes','notes',data.notes);
        document.getElementById('fhFields').innerHTML=html;
        document.getElementById('fhShade').classList.add('open');
        document.getElementById('fhSlide').classList.add('open');
    };
        window.fhClose=()=>{document.getElementById('fhShade').classList.remove('open');document.getElementById('fhSlide').classList.remove('open');};
        window.fhDelete=(tab,id)=>{if(!confirm('Delete this record? This action will be logged.'))return;document.getElementById('fhDelTab').value=tab;document.getElementById('fhDelId').value=id;document.getElementById('fhDeleteForm').submit();};
        document.addEventListener('keydown',e=>{if(e.key==='Escape')fhClose();});
    })();
</script>
<?php pageFooter(); ?>
