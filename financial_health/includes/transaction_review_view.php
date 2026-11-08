<?php
require_once __DIR__.'/transaction_review.php';
$from=isset($_GET['from'])?fhDate($_GET['from']):date('Y-m-01');
$to=isset($_GET['to'])?fhDate($_GET['to']):date('Y-m-d');
if($from>$to) { $to=$from; }
$review=khFhTransactionReview($bookId,$from,$to);
?>
<div class="card shadow-sm"><div class="card-header bg-white"><strong>Transaction Accounting Review</strong></div><div class="card-body">
<div class="alert alert-warning"><strong>Review-only:</strong> these classifications are suggestions, not posted journals. This report does not change cash, stock, customer balances, invoices or financial statements. Existing draft journals remain drafts.</div>
<form method="get" class="form-inline mb-3">
<input type="hidden" name="bsid" value="<?=fhEsc($bsid)?>"><input type="hidden" name="tab" value="transactions">
<label class="mr-2">From</label><input class="form-control mr-3 mb-2" type="date" name="from" value="<?=fhEsc($from)?>" required>
<label class="mr-2">To</label><input class="form-control mr-3 mb-2" type="date" name="to" value="<?=fhEsc($to)?>" required>
<button class="btn btn-success mb-2 mr-2">Review</button>
<a class="btn btn-outline-secondary mb-2" href="reports/transaction_review_csv.php?<?=fhEsc(http_build_query(['bsid'=>$bsid,'from'=>$from,'to'=>$to]))?>">Export CSV</a>
</form>
<p class="text-muted">Showing up to 300 most recent transactions in the selected period. For a complete export over larger periods, review in smaller date ranges.</p>
<div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>Date</th><th>Reference</th><th>Type</th><th>Details</th><th class="text-right">Cash in</th><th class="text-right">Cash out</th><th>Proposed accounting</th><th>Journal</th></tr></thead><tbody>
<?php foreach($review as $r): ?><tr>
<td><?=fhEsc($r['created_at'])?></td><td>#<?=(int)$r['id']?></td><td><?=fhEsc($r['type'])?></td><td><?=fhEsc($r['details'])?></td>
<td class="text-right"><?=fhAmount($r['cash_in'])?></td><td class="text-right"><?=fhAmount($r['cash_out'])?></td>
<td><strong><?=fhEsc($r['suggested_classification'])?></strong><div class="small text-muted"><?=fhEsc($r['explanation'])?></div></td>
<td><?php if($r['journal_entry_id']): ?>#<?=(int)$r['journal_entry_id']?> · <?=fhEsc($r['journal_status']??'unknown')?><?php else: ?><span class="text-muted">Not linked</span><?php endif;?></td>
</tr><?php endforeach; ?>
<?php if(!$review): ?><tr><td colspan="8" class="text-center text-muted">No transactions found in this period.</td></tr><?php endif; ?>
</tbody></table></div></div></div>
