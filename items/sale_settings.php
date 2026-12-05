<?php
require_once __DIR__ . '/../assets/functions.php';
require_once __DIR__ . '/../books/item_sale_catalog.php';

$bookToken = $_GET['bkid'] ?? '';
$bookId = is_string($bookToken) && $bookToken !== '' ? (int) encryptor('decrypt', $bookToken) : 0;
if (!isVerified() || !khSaleCanManagePrices($bookId) || !($book = bookFind($bookId))) {
    http_response_code(403);
    exit('You do not have permission to manage prices for this book.');
}

$productionItems = khUsesProductionItems($bookId);
$itemsUrl = './?bsid=' . rawurlencode($bookToken);
$url = 'sale_settings.php?' . http_build_query(['bkid' => $bookToken]);
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$_SESSION['kh_item_price_csrf'] ??= bin2hex(random_bytes(32));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['kh_item_price_csrf'], $csrf)) {
            throw new DomainException('Refresh this page before updating the item.');
        }
        $id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        $price = $_POST['sale_price'] ?? null;
        $code = $_POST['item_code'] ?? null;
        $barcode = $_POST['barcode'] ?? null;
        if (!$id || $id <= 0 || !is_string($price) || !is_string($code) || !is_string($barcode)
            || strlen($code) > 80 || strlen($barcode) > 80
            || ($price !== '' && (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $price) || (float) $price <= 0))) {
            throw new DomainException('Enter a positive fixed price with up to two decimal places, or leave it blank.');
        }

        $server->begin_transaction();
        try {
            $item = prepared_statements(
                'SELECT sale_price, item_kind FROM cashbook_items WHERE id=? AND book_id=? AND archived_at IS NULL FOR UPDATE',
                'ii', [$id, $bookId]
            )->fetch_assoc();
            if (!$item) {
                throw new DomainException('This item is no longer available in this book.');
            }
            if ($productionItems && $item['item_kind'] !== 'product' && $price !== '') {
                throw new DomainException('Only products can have a fixed sale price. Classify the item in Items first.');
            }
            prepared_statements(
                'UPDATE cashbook_items SET sale_price=?, item_code=?, barcode=? WHERE id=? AND book_id=?',
                'dssii', [$price === '' ? null : (float) $price, trim($code) ?: (trim($code) === '0' ? '0' : null),
                    trim($barcode) ?: (trim($barcode) === '0' ? '0' : null), $id, $bookId]
            );
            $oldPrice = (float) $item['sale_price'] > 0 ? (float) $item['sale_price'] : null;
            $newPrice = $price === '' ? null : (float) $price;
            if ($oldPrice !== $newPrice) {
                prepared_statements(
                    'INSERT INTO cashbook_item_price_history (book_id,item_id,changed_by,old_price,new_price) VALUES (?,?,?,?,?)',
                    'iiidd', [$bookId, $id, (int) auth()->id, $oldPrice, $newPrice]
                );
            }
            $server->commit();
        } catch (Throwable $error) {
            $server->rollback();
            throw $error;
        }
        $_SESSION['kh_item_price_notice'][$bookId] = ['success', 'Item sale settings saved.'];
    } catch (DomainException $error) {
        $_SESSION['kh_item_price_notice'][$bookId] = ['warning', $error->getMessage()];
    } catch (Throwable $error) {
        error_log('KashHub item price update failed: ' . $error->getMessage());
        $_SESSION['kh_item_price_notice'][$bookId] = ['danger', 'Could not update sale settings. Check the migration and try again.'];
    }
    header('Location: ' . $url, true, 303);
    exit;
}

if (($_GET['data'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $draw = max(0, (int) filter_var($_GET['draw'] ?? null, FILTER_VALIDATE_INT));
    try {
        $start = max(0, (int) filter_var($_GET['start'] ?? null, FILTER_VALIDATE_INT));
        $requestedLength = (int) filter_var($_GET['length'] ?? null, FILTER_VALIDATE_INT);
        $length = in_array($requestedLength, [10, 25, 50, 100], true) ? $requestedLength : 25;
        $rawSearch = $_GET['search']['value'] ?? '';
        $search = is_string($rawSearch) ? mb_substr(trim($rawSearch), 0, 120, 'UTF-8') : '';
        $orderFields = ['name', 'units', 'item_code', 'barcode', 'sale_price'];
        $orderIndex = (int) filter_var($_GET['order'][0]['column'] ?? null, FILTER_VALIDATE_INT);
        $sortField = $orderFields[$orderIndex] ?? 'name';
        $direction = ($_GET['order'][0]['dir'] ?? '') === 'desc' ? 'DESC' : 'ASC';

        $where = ' FROM cashbook_items WHERE book_id=? AND archived_at IS NULL';
        $total = (int) prepared_statements('SELECT COUNT(*) AS total' . $where, 'i', [$bookId])->fetch_assoc()['total'];
        $args = [$bookId];
        $types = 'i';
        if ($search !== '') {
            $fields = array_merge(['name', 'units'], khSaleCatalogColumns());
            $where .= ' AND (' . implode(' OR ', array_map(static fn ($field) => "LOCATE(?, `$field`)>0", $fields)) . ')';
            $args = array_merge($args, array_fill(0, count($fields), $search));
            $types .= str_repeat('s', count($fields));
        }
        $filtered = $search === '' ? $total
            : (int) prepared_statements('SELECT COUNT(*) AS total' . $where, $types, $args)->fetch_assoc()['total'];
        $rows = prepared_statements(
            'SELECT id,name,units,item_code,barcode,sale_price,item_kind' . $where . " ORDER BY `$sortField` $direction, id ASC LIMIT ? OFFSET ?",
            $types . 'ii', [...$args, $length, $start]
        )->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['draw'=>$draw,'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$rows],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        error_log('KashHub item sale settings list: ' . $error->getMessage());
        echo json_encode(['draw'=>$draw,'recordsTotal'=>0,'recordsFiltered'=>0,'data'=>[],
            'catalogError'=>'Could not load the item catalog. Check that the KashHub migration has run.']);
    }
    exit;
}

if (($_GET['data'] ?? '') === 'history') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $itemId = (int) filter_var($_GET['item_id'] ?? null, FILTER_VALIDATE_INT);
    try {
        $item = prepared_statements(
            'SELECT name, sale_price FROM cashbook_items WHERE id=? AND book_id=?',
            'ii', [$itemId, $bookId]
        )->fetch_assoc();
        if (!$item) {
            http_response_code(404);
            echo json_encode(['message' => 'This item could not be found in this book.']);
            exit;
        }
        $changes = prepared_statements(
            'SELECT h.old_price, h.new_price, h.created_at, h.changed_by, u.name AS changed_by_name
             FROM cashbook_item_price_history h LEFT JOIN cashbook_users u ON u.id=h.changed_by
             WHERE h.book_id=? AND h.item_id=? ORDER BY h.id DESC LIMIT 50',
            'ii', [$bookId, $itemId]
        )->fetch_all(MYSQLI_ASSOC);
        echo json_encode(['item' => $item, 'changes' => $changes], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        error_log('KashHub item price history: ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['message' => 'Could not load price history. Try again.']);
    }
    exit;
}

$notice = $_SESSION['kh_item_price_notice'][$bookId] ?? null;
unset($_SESSION['kh_item_price_notice'][$bookId]);
$itemStats = null;
$rapidItems = [];
try {
    $itemStats = prepared_statements(
        'SELECT COUNT(*) AS active, COALESCE(SUM(sale_price>0),0) AS fixed
         FROM cashbook_items WHERE book_id=? AND archived_at IS NULL', 'i', [$bookId]
    )->fetch_assoc();
    $itemStats['recent'] = prepared_statements(
        'SELECT COUNT(*) AS total FROM cashbook_item_price_history
         WHERE book_id=? AND created_at>=NOW() - INTERVAL 30 DAY', 'i', [$bookId]
    )->fetch_assoc()['total'];
    $rapidItems = prepared_statements(
        'SELECT i.id, i.name, COUNT(*) AS changes_count
         FROM cashbook_item_price_history h
         INNER JOIN cashbook_items i ON i.id=h.item_id AND i.book_id=h.book_id
         WHERE h.book_id=? AND i.archived_at IS NULL AND h.created_at>=NOW() - INTERVAL 30 DAY
           AND h.old_price IS NOT NULL AND h.new_price IS NOT NULL
         GROUP BY i.id, i.name HAVING COUNT(*)>=3
         ORDER BY changes_count DESC, i.name, i.id LIMIT 10', 'i', [$bookId]
    )->fetch_all(MYSQLI_ASSOC);

} catch (Throwable $error) {
    $itemStats = null;
    error_log('KashHub item price history: ' . $error->getMessage());
}
setBook($book);
pageHeader('Item sale settings');
?>
<main class="container-fluid px-3 px-md-4 py-4">
    <a class="btn btn-sm btn-outline-secondary mb-3" href="<?=$escape($itemsUrl);?>">Back to Items</a>
    <h1 class="h3">Item sale settings</h1>
    <p class="text-muted"><?=$escape($book->name);?> · Leave a price blank to enter the rate at sale time.</p>
    <?php if ($notice): ?><div class="alert alert-<?=$escape($notice[0]);?>" role="status"><?=$escape($notice[1]);?></div><?php endif; ?>
    <?php if ($itemStats): ?>
        <div class="row mb-2">
            <?php foreach (['Active items' => (int) $itemStats['active'], 'Fixed prices' => (int) $itemStats['fixed'],
                'Rate entered at sale' => (int) $itemStats['active'] - (int) $itemStats['fixed'],
                'Price updates · last 30 days' => (int) $itemStats['recent']] as $label => $count): ?>
                <div class="col-6 col-lg-3 mb-2">
                    <div class="card card-body h-100 py-2"><span class="small text-muted"><?=$escape($label);?></span>
                        <strong class="h5 mb-0"><?=number_format($count);?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <section class="card card-body mb-3" aria-labelledby="kh-frequent-prices">
            <h2 class="h6 mb-1" id="kh-frequent-prices">Frequently changing prices</h2>
            <p class="small text-muted mb-2">Active items with at least 3 changes between fixed prices in the last 30 days.</p>
            <?php if (!$rapidItems): ?><p class="small mb-0">No items meet that threshold.</p><?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($rapidItems as $rapidItem): ?>
                        <li class="list-group-item px-0 py-1 d-flex justify-content-between">
                            <button class="btn btn-link p-0 kh-view-price-history" type="button" aria-haspopup="dialog"
                                    aria-controls="kh-price-history-dialog" data-item-id="<?=(int) $rapidItem['id'];?>">
                                <?=$escape($rapidItem['name']);?>
                            </button>
                            <span><?=number_format((int) $rapidItem['changes_count']);?> changes</span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <p class="alert alert-warning">Price history is unavailable. Run the KashHub migration to enable it.</p>
    <?php endif; ?>
    <p class="text-danger" role="status" id="kh-item-table-error" hidden></p>
    <div class="table-responsive border rounded bg-white p-2">
        <table class="table table-sm table-hover mb-0 w-100" id="kh-item-settings-table">
            <thead class="thead-light">
                <tr><th scope="col">Item</th><th scope="col">Unit</th><th scope="col">Item code</th>
                    <th scope="col">Barcode</th><th scope="col">Fixed price (UGX)</th><th scope="col">Action</th></tr>
            </thead>
            <tbody></tbody>
        </table>
    </div>
        <style>
            #kh-item-sale-dialog, #kh-price-history-dialog {
                position: fixed; inset: 0; margin: auto;
                width: min(32rem, calc(100% - 2rem)); height: fit-content;
                max-height: calc(100% - 2rem); overflow: auto;
            }
            #kh-price-history-dialog { width: min(48rem, calc(100% - 2rem)); }
            #kh-item-sale-dialog::backdrop, #kh-price-history-dialog::backdrop { background: rgba(21, 33, 40, .5); }
        </style>
        <dialog class="border-0 rounded shadow p-0" id="kh-item-sale-dialog" aria-labelledby="kh-item-sale-title">
            <form id="kh-item-sale-form" method="post" action="<?=$escape($url);?>">
                <div class="border-bottom px-3 py-3">
                    <h2 class="h5 mb-1" id="kh-item-sale-title">Edit item sale settings</h2>
                    <p class="text-muted mb-0" id="kh-item-sale-name"></p>
                </div>
                <div class="px-3 py-3">
                    <input type="hidden" name="csrf" value="<?=$escape($_SESSION['kh_item_price_csrf']);?>">
                    <input type="hidden" name="item_id" value="">
                    <div class="form-group">
                        <label for="kh-item-sale-price">Fixed price (UGX)</label>
                        <input class="form-control" id="kh-item-sale-price" name="sale_price" type="number"
                               min="0.01" max="99999999.99" step="0.01" aria-describedby="kh-item-sale-price-help">
                        <small id="kh-item-sale-price-help" class="form-text text-muted">Leave blank to enter the rate at sale time.</small>
                    </div>
                    <div class="form-group">
                        <label for="kh-item-sale-code">Item code</label>
                        <input class="form-control" id="kh-item-sale-code" name="item_code" maxlength="80">
                    </div>
                    <div class="form-group mb-0">
                        <label for="kh-item-sale-barcode">Barcode</label>
                        <input class="form-control" id="kh-item-sale-barcode" name="barcode" maxlength="80">
                    </div>
                </div>
                <div class="border-top px-3 py-3 d-flex justify-content-end">
                    <button class="btn btn-light mr-2" type="button" id="kh-item-sale-cancel">Cancel</button>
                    <button class="btn btn-success" type="submit">Save changes</button>
                </div>
            </form>
        </dialog>
        <dialog class="border-0 rounded shadow p-0" id="kh-price-history-dialog" aria-labelledby="kh-price-history-title">
            <header class="px-3 py-3 border-bottom">
                <h2 class="h5 mb-1" id="kh-price-history-title">Item price history</h2>
                <p class="text-muted mb-0" id="kh-history-item-name"></p>
            </header>
            <div class="p-3">
                <div class="border rounded bg-light p-3 mb-3">
                    <span class="d-block small text-muted">Current fixed price</span>
                    <strong class="h5 mb-0" id="kh-history-current-price">—</strong>
                </div>
                <p id="kh-history-status" class="mb-2 text-muted" role="status"></p>
                <div class="table-responsive" id="kh-history-table" hidden>
                    <table class="table table-sm mb-0">
                        <caption class="sr-only">Latest 50 recorded price changes</caption>
                        <thead><tr><th>Changed at</th><th>Previous price</th><th>New price</th><th>Changed by</th></tr></thead>
                        <tbody id="kh-history-rows"></tbody>
                    </table>
                </div>
            </div>
            <footer class="px-3 py-3 border-top text-right">
                <button class="btn btn-outline-secondary" id="kh-history-close" type="button">Close</button>
            </footer>
        </dialog>
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const historyDialog = document.getElementById('kh-price-history-dialog');
                const historyName = document.getElementById('kh-history-item-name');
                const currentPrice = document.getElementById('kh-history-current-price');
                const historyStatus = document.getElementById('kh-history-status');
                const historyTable = document.getElementById('kh-history-table');
                const historyRows = document.getElementById('kh-history-rows');
                let historyRequest;
                const formatPrice = value => value === null || Number(value) <= 0 ? 'Enter at sale'
                    : 'UGX ' + Number(value).toLocaleString('en-UG', {minimumFractionDigits: 2, maximumFractionDigits: 2});

                document.addEventListener('click', async event => {
                    const button = event.target.closest('.kh-view-price-history');
                    if (!button) return;
                    historyRequest?.abort();
                    const request = new AbortController();
                    historyRequest = request;
                    historyName.textContent = '';
                    currentPrice.textContent = '—';
                    historyStatus.textContent = 'Loading price history…';
                    historyTable.hidden = true;
                    historyRows.replaceChildren();
                    if (!historyDialog.open) historyDialog.showModal();
                    try {
                        const url = <?=json_encode($url . '&data=history&item_id=', JSON_HEX_TAG | JSON_HEX_AMP);?> + Number(button.dataset.itemId);
                        const response = await fetch(url, {signal: request.signal, headers: {Accept: 'application/json'}});
                        const result = await response.json();
                        if (request.signal.aborted) return;
                        if (!response.ok) {
                            historyStatus.textContent = result.message || 'Could not load price history.';
                            return;
                        }
                        historyName.textContent = result.item.name;
                        currentPrice.textContent = formatPrice(result.item.sale_price);
                        historyStatus.textContent = result.changes.length ? '' : 'No price changes recorded yet.';
                        for (const change of result.changes) {
                            const row = document.createElement('tr');
                            for (const text of [change.created_at, formatPrice(change.old_price), formatPrice(change.new_price),
                                change.changed_by_name ?? ('User #' + change.changed_by)]) {
                                const cell = document.createElement('td');
                                cell.textContent = text;
                                row.append(cell);
                            }
                            historyRows.append(row);
                        }
                        historyTable.hidden = !result.changes.length;
                    } catch (_) {
                        if (!request.signal.aborted) historyStatus.textContent = 'Could not load price history. Try again.';
                    }
                });
                document.getElementById('kh-history-close').addEventListener('click', () => historyDialog.close());
                historyDialog.addEventListener('close', () => historyRequest?.abort());

                const feedback = document.getElementById('kh-item-table-error');
                const showError = message => { feedback.textContent = message; feedback.hidden = false; };
                if (typeof DataTable !== 'function') {
                    showError('The table could not load. Refresh the page and try again.');
                    return;
                }
                const grid = document.getElementById('kh-item-settings-table');
                const stateKey = 'kh-item-settings-table-' + <?=json_encode($bookId);?>;
                const textRenderer = DataTable.render.text();
                const table = new DataTable(grid, {
                    serverSide: true,
                    processing: true,
                    pageLength: 25,
                    lengthMenu: [10, 25, 50, 100],
                    searchDelay: 300,
                    stateSave: true,
                    stateSaveCallback(settings, data) {
                        try { sessionStorage.setItem(stateKey, JSON.stringify(data)); } catch (_) {}
                    },
                    stateLoadCallback() {
                        try { return JSON.parse(sessionStorage.getItem(stateKey)); } catch (_) { return null; }
                    },
                    ajax: {
                        url: <?=json_encode($url . '&data=1', JSON_HEX_TAG | JSON_HEX_AMP);?>,
                        dataSrc(response) {
                            feedback.hidden = !response.catalogError;
                            if (response.catalogError) showError(response.catalogError);
                            return response.data;
                        }
                    },
                    columns: [
                        { data: 'name', render: textRenderer, defaultContent: '' },
                        { data: 'units', render: textRenderer, defaultContent: '' },
                        { data: 'item_code', render: textRenderer, defaultContent: '' },
                        { data: 'barcode', render: textRenderer, defaultContent: '' },
                        { data: 'sale_price', className: 'text-right', render(value, type) {
                            if (type !== 'display') return value;
                            return Number(value) > 0
                                ? Number(value).toLocaleString('en-UG', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                                : 'Enter at sale';
                        }},
                        { data: null, orderable: false, searchable: false,
                            render(value, type, item) {
                                const edit = '<button type="button" class="btn btn-sm btn-outline-primary kh-edit-sale-item" aria-haspopup="dialog" aria-controls="kh-item-sale-dialog">Edit</button>';
                                if (!<?=json_encode($itemStats !== null);?>) return edit;
                                return edit + '<button type="button" class="btn btn-sm btn-outline-secondary ml-1 kh-view-price-history" aria-haspopup="dialog" aria-controls="kh-price-history-dialog" data-item-id="'
                                    + Number(item.id) + '">History</button>';
                            } }
                    ],
                    language: { search: 'Find by name, code or barcode' }
                });

                const dialog = document.getElementById('kh-item-sale-dialog');
                const form = document.getElementById('kh-item-sale-form');
                const title = document.getElementById('kh-item-sale-name');
                const price = form.elements.namedItem('sale_price');
                grid.addEventListener('click', event => {
                    const button = event.target.closest('.kh-edit-sale-item');
                    if (!button) return;
                    const item = table.row(button.closest('tr')).data();
                    if (!item) return;
                    form.reset();
                    title.textContent = item.name;
                    form.elements.namedItem('item_id').value = item.id;
                    price.readOnly = <?=json_encode($productionItems);?> && item.item_kind !== 'product';
                    price.value = !price.readOnly && Number(item.sale_price) > 0 ? item.sale_price : '';
                    form.elements.namedItem('item_code').value = item.item_code ?? '';
                    form.elements.namedItem('barcode').value = item.barcode ?? '';
                    dialog.showModal();
                    price.focus();
                });
                document.getElementById('kh-item-sale-cancel').addEventListener('click', () => dialog.close());
            });
        </script>
</main>
<?php pageFooter(); ?>
