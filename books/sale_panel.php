<?php
if (!isset($bookId, $canCreate, $scope)) {
    http_response_code(404);
    return;
}
$batchReady = false;
$saleHistory = [];
$saleEsc = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
try {
    if (!empty($salePage) && $canCreate) {
        require_once __DIR__ . '/item_sale_catalog.php';
        $productionItems = khUsesProductionItems($bookId);
        $saleItems = khSaleCatalogItems($bookId, null, $productionItems);
        $saleChoices = [
            'category_id' => prepared_statements('SELECT id,name FROM cashbook_categories WHERE book_id=? ORDER BY name','i',[$bookId])->fetch_all(MYSQLI_ASSOC),
            'customer_id' => prepared_statements(
                'SELECT id,name FROM cashbook_customers WHERE book_id=? AND archived_at IS NULL'
                . (!empty($route) ? ' AND route_id=?' : '') . ' ORDER BY name',
                !empty($route) ? 'ii' : 'i', !empty($route) ? [$bookId, $routeId] : [$bookId]
            )->fetch_all(MYSQLI_ASSOC),
            'paymode_id' => prepared_statements('SELECT id,name FROM cashbook_paymodes WHERE book_id=? ORDER BY name','i',[$bookId])->fetch_all(MYSQLI_ASSOC),
        ];
        $batchReady = true;
    }
    if (in_array($scope, ['all', 'own'], true)) {
        $saleHistory = prepared_statements(
            'SELECT batch.* FROM cashbook_sale_batches batch WHERE batch.book_id=?' . ($scope === 'own' ? ' AND batch.user_id=?' : '') . ' ORDER BY batch.id DESC LIMIT 10',
            $scope === 'own' ? 'ii' : 'i', $scope === 'own' ? [$bookId, (int) auth()->id] : [$bookId]
        )->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $error) {
    error_log('KashHub batch sales panel: ' . $error->getMessage());
}
?>
<?php if (!empty($salePage) && $canCreate && $batchReady): ?>
    <?php $_SESSION['kh_batch_sale_csrf'] ??= bin2hex(random_bytes(32)); ?>
    <style>
        #kh-sale-lines input { min-width:6rem; }
        #kh-sale-results { max-height:12rem; overflow:auto; }
    </style>
    <section class="card border shadow-sm" aria-label="Sale entry">
        <div class="card-header">
            <div class="d-flex flex-wrap align-items-center" role="group" aria-label="Sale type">
                <button type="button" class="btn btn-outline-primary mr-2" data-kh-sale-type="cash_sale"
                    aria-controls="kh-batch-sale" aria-expanded="false">Cash sale</button>
                <button type="button" class="btn btn-outline-primary" data-kh-sale-type="credit_sale"
                    aria-controls="kh-batch-sale" aria-expanded="false">Credit sale</button>
            </div>
        </div>
        <form id="kh-batch-sale" class="card-body" hidden data-return-url="<?=$saleEsc($saleReturnUrl ?? ('sale.php?bkid=' . rawurlencode($bookToken)));?>" action="save/index.php" method="post">
            <?php if (!empty($route)): ?>
                <input type="hidden" name="route_sale_id" value="<?=(int) $routeId;?>">
            <?php endif; ?>
            <input type="hidden" name="transaction_type" value="">
            <input type="hidden" name="action" value="SaveForm">
            <input type="hidden" name="form" value="newBatchSale">
            <input type="hidden" name="book_id" value="<?=$bookId;?>">
            <input type="hidden" name="csrf" value="<?=$saleEsc($_SESSION['kh_batch_sale_csrf']);?>">
            <input type="hidden" name="batch_token" value="<?=bin2hex(random_bytes(32));?>">
            <div class="row">
                <label class="col-md-4 mb-2">Date
                    <input class="form-control" type="date" name="created_at" value="<?=$saleEsc($_SESSION['entry_date'] ?? date('Y-m-d'));?>" required>
                </label>
                <?php foreach (['category_id'=>'Category','customer_id'=>'Customer','paymode_id'=>'Payment mode'] as $field=>$label): ?>
                    <label class="col-md-4 mb-2" id="kh-sale-<?=$field;?>"><?=$label;?>
                        <select class="form-control" name="<?=$field;?>" <?=$field === 'category_id' ? 'required' : '';?>>
                            <option value="">Select <?=$saleEsc(strtolower($label));?></option>
                            <?php foreach ($saleChoices[$field] as $choice): ?>
                                <option value="<?=(int) $choice['id'];?>"><?=$saleEsc($choice['name']);?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
            </div>
            <label for="kh-sale-search" class="h6 mt-2">Find <?=$productionItems ? 'a product' : 'an item';?></label>
            <input type="search" id="kh-sale-search" class="form-control" placeholder="Search name, item code or scan barcode" autocomplete="off">
            <div id="kh-sale-results" class="list-group mt-1"></div>
            <div class="table-responsive mt-3">
                <table class="table table-sm">
                    <thead><tr><th>Item</th><th>Quantity</th><th>Unit rate</th><th>Line amount (UGX)</th><th></th></tr></thead>
                    <tbody id="kh-sale-lines"></tbody>
                </table>
            </div>
            <p class="text-right h6">Sale total · UGX <span id="kh-sale-total">0.00</span></p>
            <p id="kh-sale-feedback" class="text-danger mb-1" role="status"></p>
            <div class="d-flex justify-content-end border-top pt-3">
                <button type="submit" class="btn btn-success" disabled>Save sale</button>
            </div>
        </form>
    </section>
    <script type="application/json" id="kh-sale-items"><?=json_encode($saleItems, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);?></script>
    <script src="batch_sale.js?v=<?=filemtime(__DIR__ . '/batch_sale.js');?>" defer></script>
<?php elseif (!empty($salePage) && $canCreate): ?>
    <p class="small text-muted px-3">Run the KashHub migration to enable multi-item sales.</p>
<?php endif; ?>
<?php if ($saleHistory): ?>
    <section class="card card-body mt-3">
        <h2 class="h5">Recent multi-item sales</h2>
        <?php foreach ($saleHistory as $batch): ?>
            <?php
            $lines = prepared_statements(
                'SELECT line.*, tx.id AS current_id, tx.user_id AS transaction_user_id
                 FROM cashbook_sale_batch_lines line LEFT JOIN cashbook_transactions tx
                   ON tx.id=line.transaction_id AND tx.book_id=? WHERE line.batch_id=? ORDER BY line.id',
                'ii', [$bookId, (int) $batch['id']]
            )->fetch_all(MYSQLI_ASSOC);
            ?>
            <details class="border-top py-2">
                <summary>Sale #<?=(int) $batch['id'];?> · <?=$saleEsc($batch['sale_date']);?> · <?=$batch['sale_type'] === 'credit_sale' ? 'Credit sale' : 'Cash sale';?>
                    · UGX <?=number_format(array_sum(array_column($lines, 'amount')),2);?>
                </summary>
                <p class="small text-muted mb-1 mt-2">Original sale details</p>
                <div class="table-responsive mt-2">
                    <table class="table table-sm mb-0">
                        <caption class="sr-only">Original sale item details</caption>
                        <thead><tr><th>Transaction</th><th>Item</th><th>Quantity</th><th>Rate</th><th>Amount (UGX)</th><th></th></tr></thead>
                        <tbody>
                            <?php foreach ($lines as $line): ?>
                                <tr>
                                    <td>#<?=(int) $line['transaction_id'];?></td><td><?=$saleEsc($line['item_name']);?></td>
                                    <td><?=rtrim(rtrim(number_format((float) $line['quantity'], 2, '.', ','), '0'), '.');?></td><td><?=rtrim(rtrim(number_format($line['rate'],6,'.',''),'0'),'.');?></td>
                                    <td><?=number_format($line['amount'],2);?></td>
                                    <td>
                                        <?php if ($line['current_id'] && $canEdit && ($scope === 'all' || (int) $line['transaction_user_id'] === (int) auth()->id)): ?>
                                            <button type="button" class="btn btn-sm btn-outline-info edit-trans" data-id="<?=(int) $line['current_id'];?>" data-type="credit">Edit transaction</button>
                                        <?php elseif (!$line['current_id']): ?>Removed<?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
