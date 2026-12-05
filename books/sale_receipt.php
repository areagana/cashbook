<?php
require_once __DIR__ . '/../assets/functions.php';
require_once __DIR__ . '/route_sales.php';

$bookToken = $_GET['bkid'] ?? '';
$saleId = filter_var($_GET['sale'] ?? '', FILTER_VALIDATE_INT);
$transactionId = filter_var($_GET['transaction'] ?? '', FILTER_VALIDATE_INT);
if (!isVerified() || !is_string($bookToken) || $bookToken === '') {
    http_response_code(403);
    exit('Sign in to view this receipt.');
}
$bookId = (int) encryptor('decrypt', $bookToken);
$book = $bookId > 0 ? bookFind($bookId) : null;
$scope = $book && empty($book->archived_at) ? khSalesPointScope($bookId) : 'none';
if ($scope === 'none') {
    http_response_code(403);
    exit('You do not have access to sales receipts for this book.');
}

$actor = (int) auth()->id;
$batch = null;
$transaction = null;
if ($saleId > 0) {
    $batch = prepared_statements(
        'SELECT * FROM cashbook_sale_batches WHERE id=? AND book_id=?'
        . ($scope === 'own' ? ' AND user_id=?' : ''),
        $scope === 'own' ? 'iii' : 'ii',
        $scope === 'own' ? [$saleId, $bookId, $actor] : [$saleId, $bookId]
    )->fetch_assoc();
}

if ($batch && empty($batch['route_id'])) {
    $transactionId = (int) (prepared_statements(
        'SELECT t.id FROM cashbook_sale_batch_lines l JOIN cashbook_transactions t ON t.id=l.transaction_id
         WHERE l.batch_id=? AND t.book_id=? AND t.user_id=? AND t.type=? ORDER BY l.id LIMIT 1',
        'iiis', [$saleId, $bookId, (int) $batch['user_id'], $batch['sale_type']]
    )->fetch_assoc()['id'] ?? 0);
}
if ($transactionId > 0 && ($saleId <= 0 || $batch)) {
    $transaction = prepared_statements(
        "SELECT t.id,t.type,t.created_at,t.details,t.quantity,t.rate,
            CASE WHEN t.type='cash_sale' THEN t.credit_amount ELSE t.debit_amount END AS amount,
            c.name,c.contact,c.address,u.name AS seller_name,p.name AS payment_name
         FROM cashbook_transactions t
         LEFT JOIN cashbook_customers c ON c.id=t.customer_id AND c.book_id=t.book_id
         LEFT JOIN cashbook_users u ON u.id=t.user_id
         LEFT JOIN cashbook_paymodes p ON p.id=t.paymode_id AND p.book_id=t.book_id
         WHERE t.id=? AND t.book_id=? AND t.type IN ('cash_sale','credit_sale')"
        . ($scope === 'own' ? ' AND t.user_id=?' : ''),
        $scope === 'own' ? 'iii' : 'ii',
        $scope === 'own' ? [$transactionId, $bookId, $actor] : [$transactionId, $bookId]
    )->fetch_assoc();
}
if (!$batch && !$transaction) {
    http_response_code(404);
    exit('Receipt not found.');
}

if ($batch) {
    $lines = prepared_statements(
        'SELECT item_name, quantity, rate, amount FROM cashbook_sale_batch_lines WHERE batch_id=? ORDER BY id',
        'i', [$saleId]
    )->fetch_all(MYSQLI_ASSOC);
    $snapshot = json_decode($batch['customer_snapshot'] ?? '', true);
    $customer = is_array($snapshot) ? $snapshot : ($transaction ?? []);
    $credit = $batch['sale_type'] === 'credit_sale';
    $date = $batch['sale_date'];
    $routeName = $batch['route_name'];
    $seller = $batch['seller_name'] ?? $transaction['seller_name'] ?? '';
    $payment = $batch['payment_name'] ?? $transaction['payment_name'] ?? '';
    $receiptTotal = $batch['sale_total'] ?? array_sum(array_column($lines, 'amount'));
    $reference = 'Sale #' . $saleId;
} else {
    $lines = [[
        'item_name' => $transaction['details'],
        'quantity' => $transaction['quantity'],
        'rate' => $transaction['rate'] ?: ((float) $transaction['quantity'] > 0
            ? (float) $transaction['amount'] / (float) $transaction['quantity'] : null),
        'amount' => $transaction['amount'],
    ]];
    $customer = $transaction;
    $credit = $transaction['type'] === 'credit_sale';
    $date = substr($transaction['created_at'], 0, 10);
    $routeName = '';
    $seller = $transaction['seller_name'];
    $payment = $transaction['payment_name'];
    $receiptTotal = $transaction['amount'];
    $reference = 'Transaction #' . $transactionId;
}
$paper = ($_GET['paper'] ?? '') === '58' ? 58 : 80;
$receiptUrl = khSalesReceiptUrl($bookToken, $batch ? $saleId : null, $transactionId);
$returnFilters = is_array($_GET['back'] ?? null) ? $_GET['back'] : [];
$returnRoute = filter_var($_GET['return_route'] ?? '', FILTER_VALIDATE_INT);
if ($returnRoute > 0 && !isset($returnFilters['route'])) $returnFilters['route'] = $returnRoute;
$returnFilters = array_filter(
    array_intersect_key($returnFilters, array_flip(['route','from','through','seller','customer','item','sale_type','sales_page'])),
    static fn ($value) => is_scalar($value)
);
if ($returnFilters) $receiptUrl .= '&' . http_build_query(['back' => $returnFilters]);
$backUrl = 'sale.php?bkid=' . rawurlencode($bookToken) . ($returnFilters ? '&' . http_build_query($returnFilters) : '');
header('Cache-Control: private, no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Receipt · <?=khRouteSaleEscape($reference);?></title>
<style>
    body { margin: 0; color: #111; font: 12px/1.35 Arial, sans-serif; }
    main { width: min(100%, <?=($paper - 8);?>mm); margin: 0 auto; padding: 3mm; box-sizing: border-box; overflow-wrap: anywhere; }
    h1 { font-size: 16px; margin: 0 0 4px; }
    p { margin: 3px 0; }
    header { text-align: center; }
    hr { border: 0; border-top: 1px dashed; margin: 8px 0; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 3px 0; }
    td:last-child { text-align: right; white-space: nowrap; padding-left: 4px; }
    .receipt-paper { margin-bottom: 12px; text-align: center; }
    .receipt-actions { display: flex; gap: 8px; margin-top: 14px; padding-top: 10px; border-top: 1px solid #ddd; }
    .receipt-actions > * {
        flex: 1; display: inline-flex; justify-content: center; align-items: center;
        padding: 8px; min-height: 36px; box-sizing: border-box; border: 1px solid #667085;
        border-radius: 4px; background: #fff; color: #172b36; font: inherit;
        font-weight: bold; text-decoration: none; cursor: pointer;
    }
    .receipt-actions button { background: #18783f; border-color: #18783f; color: #fff; }
    @page { margin: 0; }
    @media print {
        main { margin: 0; }
        .receipt-paper, .receipt-actions { display: none; }
        tr { break-inside: avoid; }
    }
</style>
</head>
<body>
<main>
    <nav class="receipt-paper" aria-label="Receipt paper size">
        <a href="<?=khRouteSaleEscape($receiptUrl . '&paper=58');?>" <?=$paper === 58 ? 'aria-current="page"' : '';?>>58 mm</a>
        &middot;
        <a href="<?=khRouteSaleEscape($receiptUrl . '&paper=80');?>" <?=$paper === 80 ? 'aria-current="page"' : '';?>>80 mm</a>
    </nav>
    <header>
        <h1><?=khRouteSaleEscape($book->name);?></h1>
        <p><?=$credit ? 'Credit sale' : 'Cash sale';?> receipt · <?=khRouteSaleEscape($reference);?></p>
        <p><?=khRouteSaleEscape($date);?></p>
    </header>
    <hr>
    <?php if ($routeName): ?><p>Route <?=khRouteSaleEscape($routeName);?></p><?php endif; ?>
    <?php if ($seller): ?><p>Seller <?=khRouteSaleEscape($seller);?></p><?php endif; ?>
    <p>Customer <?=khRouteSaleEscape($customer['name'] ?? 'Walk-in');?></p>
    <?php if (!empty($customer['contact'])): ?><p>Phone <?=khRouteSaleEscape($customer['contact']);?></p><?php endif; ?>
    <?php if (!empty($customer['address'])): ?><p>Address <?=khRouteSaleEscape($customer['address']);?></p><?php endif; ?>
    <?php if (!$credit): ?><p>Payment <?=khRouteSaleEscape($payment ?: '—');?></p><?php endif; ?>
    <hr>
    <table aria-label="Sale items">
        <tbody>
        <?php foreach ($lines as $line): ?>
            <tr>
                <td>
                    <?=khRouteSaleEscape($line['item_name']);?>
                    <?php if ((float) $line['quantity'] > 0 && $line['rate'] !== null): ?><br>
                        <?=rtrim(rtrim(number_format((float) $line['quantity'], 2, '.', ''), '0'), '.');?>
                        &times;
                        <?=rtrim(rtrim(number_format((float) $line['rate'], 6, '.', ''), '0'), '.');?>
                    <?php endif; ?>
                </td>
                <td><?=number_format((float) $line['amount'], 2);?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td><strong><?=$credit ? 'On credit at sale' : 'Paid at sale';?></strong></td>
            <td><strong>UGX <?=number_format((float) $receiptTotal, 2);?></strong></td></tr></tfoot>
    </table>
    <div class="receipt-actions">
        <a href="<?=khRouteSaleEscape($backUrl);?>">CANCEL</a>
        <button type="button" onclick="window.print()">PRINT</button>
    </div>
</main>
</body>
</html>
