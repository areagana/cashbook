<?php
require_once __DIR__ . '/../assets/functions.php';
require_once __DIR__ . '/route_sales.php';

$bookToken = $_GET['bkid'] ?? '';
if (!isVerified() || !is_string($bookToken) || $bookToken === '') {
    http_response_code(403);
    exit('Sign in to open your routes.');
}
$bookId = (int) encryptor('decrypt', $bookToken);
$book = $bookId > 0 ? bookFind($bookId) : null;
if (!$book) {
    http_response_code(404);
    exit('Book not found.');
}
$canView = khCanUseAssignedRoutes($bookId, 'routes.statement');
$canAdd = khCanUseAssignedRoutes($bookId, 'routes.customers.create');
$canSell = khCanRecordRouteSale($bookId) || khCan('transactions.create', $bookId);
if (!$canView && !$canAdd) {
    http_response_code(403);
    exit('You do not have access to the route workspace for this book.');
}

header('Cache-Control: private, no-store');
$userId = (int) auth()->id;
$routes = prepared_statements(
    khRouteSalesSelect() . ' WHERE r.book_id=? AND COALESCE(m.login_user_id,r.sales_user_id)=? ORDER BY r.name,r.id',
    'ii', [$bookId, $userId]
)->fetch_all(MYSQLI_ASSOC);
$routeId = filter_var($_GET['route'] ?? ($routes[0]['id'] ?? 0), FILTER_VALIDATE_INT);
$route = null;
foreach ($routes as $candidate) {
    if ((int) $candidate['id'] === $routeId) $route = $candidate;
}
if (!$route && isset($_GET['route'])) {
    http_response_code(404);
    exit('This route is unavailable for your account.');
}

$tokenQuery = 'bkid=' . rawurlencode($bookToken);
$url = 'my_routes.php?' . $tokenQuery;
$routeUrl = $url . ($route ? '&route=' . $routeId : '');
$_SESSION['kh_route_customer_csrf'] ??= bin2hex(random_bytes(32));
$success = $_SESSION['kh_route_customer_created'][$bookId][$routeId] ?? false;
unset($_SESSION['kh_route_customer_created'][$bookId][$routeId]);
$customerFields = ['name' => 'Customer name', 'contact' => 'Phone', 'address' => 'Address'];
$customerInput = [];
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf = $_POST['csrf'] ?? null;
    if (!$canAdd || !$route || !is_string($csrf) || !hash_equals($_SESSION['kh_route_customer_csrf'], $csrf)) {
        http_response_code(403);
        exit('Customer creation denied. Reopen your assigned route and try again.');
    }
    try {
        foreach ($customerFields as $key => $label) {
            $value = $_POST[$key] ?? '';
            if (!is_string($value) || mb_strlen(trim($value)) > 255) {
                throw new DomainException('Check the customer details. Each field allows up to 255 characters.');
            }
            $customerInput[$key] = trim($value);
        }
        if ($customerInput['name'] === '') throw new DomainException('Enter the customer name.');

        if (!$server->begin_transaction()) throw new RuntimeException('Unable to start customer creation.');
        try {
            $assignedRoute = khRouteSaleAssignment($bookId, $routeId, $userId);
            $customerId = prepared_statements(
                'INSERT INTO cashbook_customers (name,contact,address,book_id,route_id,route_manager_id,user_id)
                 VALUES (?,?,?,?,?,?,?)',
                'sssiiii', [$customerInput['name'], $customerInput['contact'], $customerInput['address'],
                    $bookId, $routeId, $assignedRoute['route_manager_id'], $userId]
            );
            if ((int) $customerId <= 0) throw new RuntimeException('Customer creation failed.');
            prepared_statements('INSERT INTO cashbook_customer_route (route_id,customer_id) VALUES (?,?)',
                'ii', [$routeId, $customerId]);
            if (!$server->commit()) throw new RuntimeException('Unable to commit the route customer.');
        } catch (Throwable $failure) {
            $server->rollback();
            throw $failure;
        }
        $_SESSION['kh_route_customer_created'][$bookId][$routeId] = true;
        header('Location: ' . $routeUrl, true, 303);
        exit;
    } catch (DomainException $failure) {
        $error = $failure->getMessage();
    } catch (Throwable $failure) {
        error_log('KashHub route customer save: ' . $failure->getMessage());
        $error = 'Unable to save the customer. Check your customer list before retrying.';
    }
}

$customers = $activity = [];
$cashTotal = $creditTotal = $saleCount = 0;
$today = new DateTimeImmutable('today', new DateTimeZone('Africa/Kampala'));
$from = $_GET['from'] ?? $today->format('Y-m-01');
$to = $_GET['to'] ?? $today->format('Y-m-d');
$isDate = static fn ($value) => is_string($value) &&
    preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) &&
    checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
$dateRangeValid = $isDate($from) && $isDate($to) && $from <= $to;
if ($route && $canView) {
    $customers = prepared_statements(
        'SELECT c.id,c.name,c.contact,c.address,
            (SELECT CASE WHEN COUNT(*)=1 THEN MAX(b.balance) ELSE NULL END
             FROM cashbook_customer_balances b WHERE b.book_id=c.book_id AND b.customer_id=c.id) AS balance
         FROM cashbook_customers c WHERE c.book_id=? AND c.route_id=? AND c.archived_at IS NULL
         ORDER BY c.name,c.id',
        'ii', [$bookId, $routeId]
    )->fetch_all(MYSQLI_ASSOC);

    if ($dateRangeValid) {
        $where = ' FROM cashbook_sale_batches WHERE book_id=? AND route_id=? AND sale_date BETWEEN ? AND ?';
        $params = [$bookId, $routeId, $from, $to];
        $totals = prepared_statements(
            "SELECT COUNT(*) AS sale_count,
                COALESCE(SUM(CASE WHEN sale_type='cash_sale' THEN sale_total END),0) AS cash_total,
                COALESCE(SUM(CASE WHEN sale_type='credit_sale' THEN sale_total END),0) AS credit_total"
                . $where,
            'iiss', $params
        )->fetch_assoc();
        $saleCount = (int) $totals['sale_count'];
        $cashTotal = (float) $totals['cash_total'];
        $creditTotal = (float) $totals['credit_total'];
        $activity = prepared_statements(
            'SELECT id,user_id,seller_name,sale_date,sale_type,sale_total,customer_snapshot' . $where
            . ' ORDER BY sale_date DESC,id DESC LIMIT 100',
            'iiss', $params
        )->fetch_all(MYSQLI_ASSOC);
    }
}

setBook($book);
pageHeader('My routes');
$esc = 'khRouteSaleEscape';
?>
<style>
    .kh-route-dialog {
        position: fixed;
        inset: 0;
        margin: auto;
        width: min(36rem, calc(100% - 2rem));
        height: fit-content;
        max-height: calc(100% - 2rem);
        overflow: auto;
    }
    .kh-route-dialog--statement { width: min(70rem, calc(100% - 2rem)); }
    .kh-route-dialog::backdrop { background-color: rgba(0, 0, 0, .45); }
</style>
<main class="container-fluid px-3 px-md-4 py-4">
    <div class="d-flex flex-wrap align-items-start justify-content-between mb-3">
        <div>
            <h1 class="h3 mb-1">My routes</h1>
            <p class="text-muted mb-0"><?=$esc($book->name);?></p>
        </div>
        <a class="btn btn-outline-secondary" href="../business/">Business home</a>
    </div>

    <?php if (!$routes): ?>
        <p class="alert alert-info">No routes are assigned to your login.</p>
    <?php else: ?>
        <nav class="mb-3" aria-label="Your assigned routes">
            <?php foreach ($routes as $choice): ?>
                <?php $active = (int) $choice['id'] === $routeId; ?>
                <a class="btn <?=$active ? 'btn-primary' : 'btn-outline-primary';?> mr-2 mb-1"
                    href="<?=$esc($url . '&route=' . (int) $choice['id']);?>" <?=$active ? 'aria-current="page"' : '';?>>
                    <?=$esc($choice['name']);?>
                </a>
            <?php endforeach; ?>
        </nav>
        <section class="card card-body mb-3" aria-labelledby="route-name">
            <div class="d-flex flex-wrap align-items-start justify-content-between">
                <div>
                    <h2 class="h5 mb-1" id="route-name"><?=$esc($route['name']);?></h2>
                    <?php if ($route['details'] !== ''): ?><p class="text-muted mb-0"><?=$esc($route['details']);?></p><?php endif; ?>
                </div>
                <div class="d-flex flex-wrap mt-2 mt-md-0">
                    <?php if ($canAdd): ?>
                        <button class="btn btn-primary mr-2 mb-1" type="button"
                            data-route-dialog="route-customer-dialog" aria-haspopup="dialog"
                            aria-controls="route-customer-dialog">Add customer</button>
                    <?php endif; ?>
                    <?php if ($canView): ?>
                        <button class="btn btn-outline-primary mr-2 mb-1" type="button"
                            data-route-dialog="route-statement-dialog" aria-haspopup="dialog"
                            aria-controls="route-statement-dialog">Route sales statement</button>
                    <?php endif; ?>
                    <?php if ($canSell): ?>
                        <a class="btn btn-success mb-1" href="<?=$esc('sale.php?' . $tokenQuery . '&route=' . $routeId);?>">Sales point</a>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php if ($success): ?><p class="alert alert-success" role="status">Customer added to <?=$esc($route['name']);?>.</p><?php endif; ?>
        <?php if ($canAdd): ?>
            <dialog id="route-customer-dialog" class="kh-route-dialog rounded shadow border-0 p-4"
                aria-labelledby="route-customer-heading" <?=$error ? 'data-route-reopen' : '';?>>
                <h2 class="h5 mb-0" id="route-customer-heading">Add customer</h2>
                <?php if ($error): ?><p class="alert alert-danger mt-3" role="alert"><?=$esc($error);?></p><?php endif; ?>
                <form class="mt-3" method="post" action="<?=$esc($routeUrl);?>">
                    <input type="hidden" name="csrf" value="<?=$esc($_SESSION['kh_route_customer_csrf']);?>">
                    <div class="form-row">
                        <?php foreach ($customerFields as $key => $label): ?>
                            <div class="form-group col-md-4">
                                <label for="route-customer-<?=$key;?>"><?=$esc($label);?></label>
                                <input class="form-control" id="route-customer-<?=$key;?>" name="<?=$key;?>"
                                    type="<?=$key === 'contact' ? 'tel' : 'text';?>" maxlength="255"
                                    value="<?=$esc($customerInput[$key] ?? '');?>" <?=$key === 'name' ? 'required' : '';?>>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="d-flex justify-content-end">
                        <button class="btn btn-light mr-2" type="button" data-route-close>Cancel</button>
                        <button class="btn btn-success" type="submit">Save customer</button>
                    </div>
                </form>
            </dialog>
        <?php endif; ?>
        <?php if ($canView): ?>
            <dialog id="route-statement-dialog" class="kh-route-dialog kh-route-dialog--statement rounded shadow border-0 p-4"
                aria-labelledby="route-statement-heading"
                <?=(!$error && (isset($_GET['from']) || isset($_GET['to']))) ? 'data-route-reopen' : '';?>>
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <h2 class="h5 mb-0" id="route-statement-heading">Route sales statement</h2>
                    <button class="btn btn-sm btn-outline-secondary ml-2" type="button" data-route-close>Close</button>
                </div>
                <form class="form-inline mb-3" method="get">
                    <input type="hidden" name="bkid" value="<?=$esc($bookToken);?>">
                    <input type="hidden" name="route" value="<?=$routeId;?>">
                    <label class="mr-2" for="route-from">From</label>
                    <input class="form-control mr-3" type="date" name="from" id="route-from" value="<?=$isDate($from) ? $esc($from) : '';?>" required>
                    <label class="mr-2" for="route-to">Through</label>
                    <input class="form-control mr-3" type="date" name="to" id="route-to" value="<?=$isDate($to) ? $esc($to) : '';?>" required>
                    <button class="btn btn-outline-primary" type="submit">Apply dates</button>
                </form>
                <?php if (!$dateRangeValid): ?>
                    <p class="alert alert-warning mb-0">Choose a valid date range.</p>
                <?php else: ?>
                    <div class="row mb-3">
                        <div class="col-md-4"><strong>Cash sales</strong><br>UGX <?=number_format($cashTotal, 2);?></div>
                        <div class="col-md-4"><strong>Credit sales</strong><br>UGX <?=number_format($creditTotal, 2);?></div>
                        <div class="col-md-4"><strong>Sales recorded</strong><br><?=number_format($saleCount);?></div>
                    </div>
                    <p class="small text-muted">Amounts are shown as originally posted at the sales point.</p>
                    <?php if ($saleCount > count($activity)): ?>
                        <p class="small text-muted">Showing the latest <?=count($activity);?> sales. The totals cover all sales in the selected period.</p>
                    <?php endif; ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Sale</th><th>Date</th><th>Type</th><th>Customer</th><th>Seller</th><th class="text-right">UGX</th></tr></thead>
                            <tbody>
                            <?php if (!$activity): ?><tr><td colspan="6">No route sales in this period.</td></tr><?php endif; ?>
                            <?php foreach ($activity as $sale): ?>
                                <?php
                                $snapshot = json_decode($sale['customer_snapshot'] ?? '', true) ?: [];
                                $saleId = (int) $sale['id'];
                                ?>
                                <tr>
                                    <td>
                                        <?php if ($canSell && (int) $sale['user_id'] === $userId): ?>
                                            <a href="<?=$esc('sale_receipt.php?' . $tokenQuery . '&sale=' . $saleId);?>">#<?=$saleId;?></a>
                                        <?php else: ?>#<?=$saleId;?><?php endif; ?>
                                    </td>
                                    <td><?=$esc($sale['sale_date']);?></td>
                                    <td><?=$sale['sale_type'] === 'credit_sale' ? 'Credit' : 'Cash';?></td>
                                    <td><?=$esc($snapshot['name'] ?? 'Walk-in');?></td>
                                    <td><?=$esc($sale['seller_name']);?></td>
                                    <td class="text-right"><?=number_format((float) $sale['sale_total'], 2);?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </dialog>
            <section class="card card-body">
                <h2 class="h5">Route customers</h2>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Customer</th><th>Phone</th><th>Address</th><th class="text-right">Current balance (UGX)</th></tr></thead>
                        <tbody>
                        <?php if (!$customers): ?><tr><td colspan="4">No active customers on this route.</td></tr><?php endif; ?>
                        <?php foreach ($customers as $customer): ?>
                            <tr>
                                <td><?=$esc($customer['name']);?></td>
                                <td><?=$esc($customer['contact']);?></td>
                                <td><?=$esc($customer['address']);?></td>
                                <td class="text-right"><?=$customer['balance'] === null ? '—' : number_format((float) $customer['balance'], 2);?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
<script>
(() => {
    const buttons = document.querySelectorAll('[data-route-dialog]');
    buttons.forEach(button => {
        const dialog = document.getElementById(button.dataset.routeDialog);
        button.addEventListener('click', () => dialog.showModal());
        dialog.querySelector('[data-route-close]').addEventListener('click', () => dialog.close());
    });
    document.querySelector('[data-route-reopen]')?.showModal();
})();
</script>
<?php pageFooter(); ?>
