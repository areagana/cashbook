<?php
require_once __DIR__.'/capital_link.php';
$cashRows=khFhCashCapitalLinks($bookId);
?>
<div class="card shadow-sm">
<div class="card-header bg-white"><strong>Classify Existing Cash Injections</strong></div>
<div class="card-body">
<p class="text-muted">Confirm personal capital for an existing <strong>opening cash</strong> record. This creates a balanced <strong>draft</strong> journal and links the source record. It does not add cash again, create a second equity-register entry, or change the existing cashbook.</p>
<div class="table-responsive"><table class="table table-sm table-hover">
<thead><tr><th>Date</th><th>Opening cash record</th><th class="text-right">Amount (UGX)</th><th>Status / action</th></tr></thead>
<tbody>
<?php foreach($cashRows as $x): ?><tr>
<td><?=fhEsc($x['as_of_date'])?></td><td><?=fhEsc($x['description'])?></td><td class="text-right"><?=fhAmount($x['amount'])?></td>
<td><?php if($x['link_id']): ?><span class="badge badge-success">Owner capital classified · Draft #<?=(int)$x['journal_entry_id']?></span>
<?php else: ?>
<form method="post" action="includes/capital_link_action.php" onsubmit="return confirm('Confirm this cash came from the owner personally? This will create a DRAFT accounting classification, not a new cash receipt.')">
<input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>">
<input type="hidden" name="csrf" value="<?=fhEsc($_SESSION['kh_fh_csrf'])?>">
<input type="hidden" name="source_id" value="<?=(int)$x['id']?>">
<label><input type="checkbox" name="confirm_personal" value="yes" required> Personal funds</label>
<button type="submit" class="btn btn-sm btn-outline-success ml-2">Classify as capital</button>
</form>
<?php endif; ?></td></tr><?php endforeach; ?>
<?php if(!$cashRows): ?><tr><td colspan="4" class="text-center text-muted p-4">No opening cash records found for this business.</td></tr><?php endif;?>
</tbody></table></div>
<div class="alert alert-info mt-3 mb-0">Do not classify cash that came from sales, loans, collections or transfers as owner capital. Other source types will be mapped separately after verifying KashHub transaction conventions.</div>
</div></div>
