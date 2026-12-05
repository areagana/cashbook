<?php
require_once __DIR__ . '/../assets/functions.php';
require_once __DIR__ . '/route_sales.php';

$bookToken = $_GET['bkid'] ?? '';
if (!isVerified() || !is_string($bookToken) || $bookToken === '') {
    http_response_code(403);
    exit('Sign in and open an authorized book.');
}
$bookId = (int) encryptor('decrypt', $bookToken);
$book = $bookId > 0 ? bookFind($bookId) : null;
$canPostOrdinarySales = $book && khCan('transactions.create', $bookId);
$canPostRouteSales = $book && khCanRecordRouteSale($bookId);
$salesScope = $book ? khSalesPointScope($bookId) : 'none';
if (!$book || (!$canPostOrdinarySales && !$canPostRouteSales && $salesScope === 'none')) {
    http_response_code(403);
    exit('You do not have permission to enter sales for this book.');
}

$userId = (int) auth()->id;
$routeOwner = khRouteSalesOwner($book);
$saleUrl = 'sale.php?bkid=' . rawurlencode($bookToken);
$routeId = max(0, (int) ($_GET['route'] ?? 0));
$routes = [];
$daySales = null;
$today = new DateTimeImmutable('today', new DateTimeZone('Africa/Kampala'));
$canViewRouteStatement = khCanUseAssignedRoutes($bookId, 'routes.statement');
$historyType = $_GET['sale_type'] ?? '';
if (!in_array($historyType, ['cash_sale', 'credit_sale'], true)) $historyType = '';
$reviewFilters = [];
$filterOptions = [];
$filterError = '';
$from = $through = $today;
if ($salesScope === 'all') {
    $from = khSalesPointDate($_GET['from'] ?? $today->format('Y-m-d'), $today->getTimezone());
    $through = khSalesPointDate($_GET['through'] ?? $today->format('Y-m-d'), $today->getTimezone());
    if (!$from || !$through || $from > $through) $filterError = 'Choose a valid date range.';
    foreach (['seller', 'customer', 'item'] as $filter) {
        $id = filter_var($_GET[$filter] ?? '', FILTER_VALIDATE_INT);
        if ($id > 0) $reviewFilters[$filter] = $id;
    }
}
$assignmentUsers = [];
$routeReady = false;
$assignmentPage = $routeOwner && isset($_GET['assign_routes']);
try {
    $routes = prepared_statements(
        khRouteSalesSelect() . ' WHERE r.book_id=?'
        . ($routeOwner ? '' : ' AND COALESCE(m.login_user_id,r.sales_user_id)=?') . ' ORDER BY r.name, r.id',
        $routeOwner ? 'i' : 'ii', $routeOwner ? [$bookId] : [$bookId, $userId]
    )->fetch_all(MYSQLI_ASSOC);
    $assignedRoutes = array_filter($routes, static fn ($route) => (int) $route['sales_user_id'] === $userId);
    if ($assignmentPage) {
        $assignmentUsers = prepared_statements(khRouteSalesUserQuery() . ' ORDER BY u.name, u.id',
            'iii', [(int) $book->business_id, $bookId, $userId])->fetch_all(MYSQLI_ASSOC);
    }

    $routeReady = true;
    header('Cache-Control: private, no-store');
} catch (Throwable $error) {
    error_log('KashHub route sales: ' . $error->getMessage());
}

if (!$assignmentPage && $salesScope !== 'none') {
    try {
        $salesPage = filter_var($_GET['sales_page'] ?? '1', FILTER_VALIDATE_INT) ?: 1;
        if ($salesScope === 'all') $filterOptions = khSalesPointFilterOptions($bookId);
        if (!$filterError) {
            $daySales = khSalesPointTransactions(
                $bookId, $userId, $salesScope, $from, $through, $historyType, $reviewFilters, $salesPage
            );
        }
    } catch (Throwable $error) {
        error_log('KashHub sales point daily sales: ' . $error->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userToken = $_POST['route_csrf'] ?? null;
    if (!$routeReady || !$assignmentPage || !is_string($userToken) ||
        empty($_SESSION['kh_route_sales_csrf']) || !hash_equals($_SESSION['kh_route_sales_csrf'], $userToken)) {
        http_response_code(403);
        exit('Route assignment denied. Refresh the sales point and try again.');
    }
    $targetRoute = filter_var($_POST['assign_route_id'] ?? '', FILTER_VALIDATE_INT);
    $targetUser = filter_var($_POST['sales_user_id'] ?? '', FILTER_VALIDATE_INT);
    if (!in_array($targetRoute, array_map('intval', array_column(array_filter($routes, static fn ($route) => !$route['login_user_id']), 'id')), true) ||
        ($targetUser !== 0 && !in_array($targetUser, array_map('intval', array_column($assignmentUsers, 'id')), true))) {
        http_response_code(422);
        exit('Choose a route and a user from this business or book.');
    }
    prepared_statements('UPDATE cashbook_routes r LEFT JOIN cashbook_route_managers m ON m.id=r.managers AND m.book_id=r.book_id
         SET r.sales_user_id=? WHERE r.id=? AND r.book_id=? AND m.login_user_id IS NULL',
        'iii', [$targetUser ?: null, $targetRoute, $bookId]);
    $_SESSION['kh_route_assignment_saved'][$bookId] = true;
    header('Location: ' . $saleUrl . '&assign_routes=1', true, 303);
    exit;
}

$assignmentSaved = !empty($_SESSION['kh_route_assignment_saved'][$bookId]);
unset($_SESSION['kh_route_assignment_saved'][$bookId]);
$assignedRoutes ??= [];
if ($routeId === 0 && count($assignedRoutes) === 1) {
    $onlyRoute = reset($assignedRoutes);
    $routeId = (int) $onlyRoute['id'];
}
$route = null;
foreach ($assignedRoutes as $assignedRoute) {
    if ((int) $assignedRoute['id'] === $routeId) $route = $assignedRoute;
}
$saleReturnUrl = $saleUrl . ($route ? '&route=' . $routeId : '');
$salePage = !$assignmentPage && (($route && ($canPostOrdinarySales || $canPostRouteSales)) || ($canPostOrdinarySales && !$assignedRoutes && $routeId === 0));
$reviewQuery = $reviewFilters;
if ($salesScope === 'all') {
    if ($from) $reviewQuery['from'] = $from->format('Y-m-d');
    if ($through) $reviewQuery['through'] = $through->format('Y-m-d');
}
$reviewUrl = $saleReturnUrl . ($reviewQuery ? '&' . http_build_query($reviewQuery) : '');
$pageUrl = $reviewUrl . ($historyType === '' ? '' : '&sale_type=' . $historyType);
$receiptReturn = $reviewQuery;
if ($route) $receiptReturn['route'] = $routeId;
if ($historyType !== '') $receiptReturn['sale_type'] = $historyType;
if (($daySales['page'] ?? 1) > 1) $receiptReturn['sales_page'] = $daySales['page'];
$receiptReturnQuery = $receiptReturn ? '&' . http_build_query(['back' => $receiptReturn]) : '';
$bookReturnUrl = $canPostOrdinarySales ? './?bkid=' . rawurlencode($bookToken) : '../business/';
$canCreate = true;
$scope = 'none';
setBook($book);
$saleConfirmation = $_SESSION['kh_batch_sale_confirmation'][$bookId] ?? null;
unset($_SESSION['kh_batch_sale_confirmation'][$bookId]);
pageHeader('New sale');
?>
<main class="container-fluid px-3 px-md-4 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start mb-3">
        <div>
            <h1 class="h3 mb-1">Sales point</h1>
            <p class="text-muted mb-0"><?=htmlspecialchars((string) $book->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');?></p>
        </div>
        <div class="d-flex flex-wrap">
            <?php if ($canViewRouteStatement || khCanUseAssignedRoutes($bookId, 'routes.customers.create')): ?>
                <a href="<?=khRouteSaleEscape('my_routes.php?bkid=' . rawurlencode($bookToken) . ($route ? '&route=' . $routeId : ''));?>"
                    class="btn btn-outline-primary mr-2">My routes</a>
            <?php endif; ?>
            <a href="<?=$bookReturnUrl;?>" class="btn btn-outline-secondary"><?=$canPostOrdinarySales ? 'Back to book' : 'Business home';?></a>
        </div>
    </div>
    <?php if ($saleConfirmation): ?>
        <div class="alert alert-success" role="status">
            <strong><?=$saleConfirmation['already_saved'] ? 'Sale was already saved.' : 'Sale saved successfully.';?></strong>
            Sale #<?=(int) $saleConfirmation['batch_id'];?> &middot;
            <?=(int) $saleConfirmation['item_count'];?> <?=$saleConfirmation['item_count'] === 1 ? 'item' : 'items';?> recorded.
            <a class="btn btn-sm btn-success ml-2"
                href="<?=khRouteSaleEscape(khSalesReceiptUrl($bookToken, (int) $saleConfirmation['batch_id']) . $receiptReturnQuery);?>">
                View receipt
            </a>
        </div>
    <?php endif; ?>
    <?php if ($routeOwner && $routeReady): ?>
        <p><a class="btn btn-outline-secondary" href="<?=khRouteSaleEscape($assignmentPage ? $saleUrl : $saleUrl . '&assign_routes=1');?>">
            <?=$assignmentPage ? 'Back to sales point' : 'Assign route sellers';?>
        </a></p>
    <?php endif; ?>
    <?php if ($assignmentPage && $routeReady): ?>
        <?php $_SESSION['kh_route_sales_csrf'] ??= bin2hex(random_bytes(32)); ?>
        <?php if ($assignmentSaved): ?><p class="alert alert-success" role="status">Route seller saved.</p><?php endif; ?>
        <h2 class="h5">Route seller assignments</h2>
        <p class="text-muted">Assign a login with permission to create transactions in this book.</p>
        <?php if (!$routes): ?><p>Create a route in this book to assign a seller.</p><?php endif; ?>
        <?php foreach ($routes as $choice): ?>
            <?php if ($choice['login_user_id']): ?>
                <p><?=khRouteSaleEscape($choice['name']);?> &middot; Login managed in Route Managers</p>
                <?php continue; ?>
            <?php endif; ?>
            <form class="d-flex flex-wrap align-items-center mb-3" method="post">
                <input type="hidden" name="route_csrf" value="<?=khRouteSaleEscape($_SESSION['kh_route_sales_csrf']);?>">
                <input type="hidden" name="assign_route_id" value="<?=(int) $choice['id'];?>">
                <label class="mr-2 mb-0" for="route-user-<?=(int) $choice['id'];?>"><?=khRouteSaleEscape($choice['name']);?></label>
                <select class="form-control w-auto mr-2" id="route-user-<?=(int) $choice['id'];?>" name="sales_user_id">
                    <option value="0">Unassigned</option>
                    <?php foreach ($assignmentUsers as $user): ?>
                        <option value="<?=(int) $user['id'];?>" <?=(int) $user['id'] === (int) $choice['sales_user_id'] ? 'selected' : '';?>>
                            <?=khRouteSaleEscape($user['name']);?> (#<?=(int) $user['id'];?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <button class="btn btn-primary" type="submit">Save assignment</button>
            </form>
        <?php endforeach; ?>
    <?php elseif (!$assignmentPage): ?>
        <?php if ($assignedRoutes): ?>
            <nav class="mb-3" aria-label="Sales routes">
                <?php foreach ($assignedRoutes as $choice): ?>
                    <a class="btn <?=((int) $choice['id'] === $routeId) ? 'btn-primary' : 'btn-outline-primary';?> mr-2 mb-1"
                        href="<?=khRouteSaleEscape($saleUrl . '&route=' . (int) $choice['id']);?>"
                        <?=((int) $choice['id'] === $routeId) ? 'aria-current="page"' : '';?>>
                        <?=khRouteSaleEscape($choice['name']);?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <?php if (!$route): ?><p>Choose your route to enter sales.</p><?php endif; ?>
        <?php elseif (!$canPostOrdinarySales || $routeId): ?>
            <p class="alert alert-warning">This sales route is unavailable for your account.</p>
        <?php endif; ?>
        <?php require __DIR__ . '/sale_panel.php'; ?>
        <?php if ($salesScope !== 'none'): ?>
            <section class="card card-body mt-3">
                <div class="d-flex flex-wrap justify-content-between align-items-start mb-2">
                    <div>
                        <h2 class="h5 mb-1"><?=$salesScope === 'own' ? 'My sales today' : 'Book sales';?></h2>
                        <p class="text-muted mb-2"><?php if ($from && $through && !$filterError): ?>
                                <?=khRouteSaleEscape($from->format('d M Y'));?>
                                <?php if ($from != $through): ?>– <?=khRouteSaleEscape($through->format('d M Y'));?><?php endif; ?>
                            <?php endif; ?></p>
                    </div>
                    <?php if ($canViewRouteStatement): ?>
                        <a class="btn btn-outline-primary btn-sm"
                            href="<?=khRouteSaleEscape('my_routes.php?bkid=' . rawurlencode($bookToken)
                                . ($route ? '&route=' . $routeId : '')
                                . '&from=' . $today->format('Y-m-01') . '&to=' . $today->format('Y-m-d'));?>">
                            Route sales statement
                        </a>
                    <?php endif; ?>
                </div>
                <?php if ($salesScope === 'all'): ?>
                    <form class="border rounded p-3 mb-3" method="get" action="sale.php">
                        <input type="hidden" name="bkid" value="<?=khRouteSaleEscape($bookToken);?>">
                        <?php if ($route): ?><input type="hidden" name="route" value="<?=$routeId;?>"><?php endif; ?>
                        <?php if ($historyType !== ''): ?><input type="hidden" name="sale_type" value="<?=khRouteSaleEscape($historyType);?>"><?php endif; ?>
                        <div class="form-row">
                            <div class="form-group col-sm-6 col-lg-2">
                                <label for="sales-from">From</label>
                                <input type="date" class="form-control" name="from" id="sales-from" required
                                    value="<?=$from ? $from->format('Y-m-d') : '';?>">
                            </div>
                            <div class="form-group col-sm-6 col-lg-2">
                                <label for="sales-through">Through</label>
                                <input type="date" class="form-control" name="through" id="sales-through" required
                                    value="<?=$through ? $through->format('Y-m-d') : '';?>">
                            </div>
                            <?php foreach (['seller'=>'Route manager / seller','customer'=>'Customer','item'=>'Item'] as $key=>$label): ?>
                                <div class="form-group col-sm-6 <?=$key === 'seller' ? 'col-lg-4' : 'col-lg-2';?>">
                                    <label for="sales-<?=$key;?>"><?=$label;?></label>
                                    <select class="form-control" name="<?=$key;?>" id="sales-<?=$key;?>">
                                        <option value="">All</option>
                                        <?php foreach ($filterOptions[$key] ?? [] as $option): ?>
                                            <option value="<?=(int) $option['id'];?>"
                                                <?=($reviewFilters[$key] ?? 0) === (int) $option['id'] ? 'selected' : '';?>>
                                                <?=khRouteSaleEscape($option['name'] ?: '#' . $option['id']);?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">Apply filters</button>
                        <a href="<?=khRouteSaleEscape($saleReturnUrl);?>" class="btn btn-sm btn-light">Reset to today</a>
                    </form>
                <?php endif; ?>
                <nav aria-label="Filter sales by type" class="mb-3">
                    <?php foreach (['' => 'All sales', 'cash_sale' => 'Cash sales', 'credit_sale' => 'Credit sales'] as $filter => $label): ?>
                        <a class="btn btn-sm <?=$historyType === $filter ? 'btn-secondary' : 'btn-outline-secondary';?>"
                            href="<?=khRouteSaleEscape($reviewUrl . ($filter === '' ? '' : '&sale_type=' . $filter));?>"
                            <?=$historyType === $filter ? 'aria-current="page"' : '';?>><?=$label;?></a>
                    <?php endforeach; ?>
                </nav>
                <?php if ($filterError): ?>
                    <p class="alert alert-warning mb-0"><?=khRouteSaleEscape($filterError);?></p>
                <?php elseif ($daySales === null): ?>
                    <p class="alert alert-warning mb-0">Sales could not be loaded. Refresh the page to try again.</p>
                <?php else: ?>
                    <?php $totals = $daySales['totals']; ?>
                    <div class="row mb-3">
                        <div class="col-sm-4"><strong>Cash sales</strong><br>UGX <?=number_format((float) $totals['cash'], 2);?></div>
                        <div class="col-sm-4"><strong>Credit sales</strong><br>UGX <?=number_format((float) $totals['credit'], 2);?></div>
                        <div class="col-sm-4"><strong>Sale lines</strong><br><?=number_format((int) $totals['line_count']);?></div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Transaction</th><th>Date</th><th>Details</th><th>Qty</th><th>Route</th><th>Seller</th>
                                <th>Type</th><th>Customer</th><th class="text-right">UGX</th><th>Receipt</th></tr></thead>
                            <tbody>
                                <?php if (!$daySales['rows']): ?><tr><td colspan="10">No sales match these filters.</td></tr><?php endif; ?>
                                <?php foreach ($daySales['rows'] as $entry): ?>
                                    <tr>
                                        <td>#<?=(int) $entry['id'];?></td>
                                        <td><?=khRouteSaleEscape(substr((string) $entry['created_at'], 0, 10));?></td>
                                        <td><?=khRouteSaleEscape($entry['details']);?></td>
                                        <td><?=khRouteSaleEscape($entry['quantity'] ?? '—');?></td>
                                        <td><?=khRouteSaleEscape($entry['route_name'] ?? '—');?></td>
                                        <td><?=khRouteSaleEscape($entry['seller_name'] ?? '—');?></td>
                                        <td><?=$entry['type'] === 'credit_sale' ? 'Credit' : 'Cash';?></td>
                                        <td><?=khRouteSaleEscape($entry['customer_name'] ?? '—');?></td>
                                        <td class="text-right"><?=number_format((float) $entry['amount'], 2);?></td>
                                        <td>
                                            <a class="btn btn-sm btn-outline-secondary"
                                                href="<?=khRouteSaleEscape(khSalesReceiptUrl(
                                                    $bookToken, $entry['batch_id'] ? (int) $entry['batch_id'] : null, (int) $entry['id']
                                                ) . $receiptReturnQuery);?>">View receipt</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($daySales['pages'] > 1): ?>
                        <nav class="mt-3" aria-label="Pages of sales">
                            <?php if ($daySales['page'] > 1): ?>
                                <a class="btn btn-outline-secondary btn-sm"
                                    href="<?=khRouteSaleEscape($pageUrl . '&sales_page=' . ($daySales['page'] - 1));?>">Previous</a>
                            <?php endif; ?>
                            <span class="mx-2">Page <?=$daySales['page'];?> of <?=$daySales['pages'];?></span>
                            <?php if ($daySales['page'] < $daySales['pages']): ?>
                                <a class="btn btn-outline-secondary btn-sm"
                                    href="<?=khRouteSaleEscape($pageUrl . '&sales_page=' . ($daySales['page'] + 1));?>">Next</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php pageFooter(); ?>
