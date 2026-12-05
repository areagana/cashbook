<?php
require_once __DIR__ . '/../../assets/functions.php';
require_once __DIR__ . '/../../assets/sms_credits.php';
require_once __DIR__ . '/../../assets/sms_marketing.php';

if (!isVerified()) {
    http_response_code(403);
    exit('Sign in to access customer SMS.');
}

$token = $_GET['bkid'] ?? '';
$bookId = is_string($token) && $token !== '' ? (int) encryptor('decrypt', $token) : 0;
$book = $bookId > 0 ? bookFind($bookId) : null;
if (!$book || !khSmsCanSendFromBook($book)) {
    http_response_code(403);
    exit('You do not have permission to send Customer SMS from this book.');
}

$businessId = (int) $book->business_id;
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$marketing = ($_GET['marketing'] ?? '') === '1';
$bookUrl = '?bkid=' . rawurlencode($token);
$pageUrl = $bookUrl . ($marketing ? '&marketing=1' : '');
$gatewayProblem = null;
try {
    $config = khCustomerSmsGatewayConfig($gatewayProblem);
} catch (Throwable $error) {
    $config = null;
    $gatewayProblem = 'The website could not load SMS provider settings from its database.';
    error_log('KashHub customer SMS provider configuration unavailable, code: ' . (int) $error->getCode());
}
$_SESSION['kh_customer_sms_csrf'] ??= bin2hex(random_bytes(32));
$maxRecipients = 20;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf = $_POST['csrf'] ?? '';
    $requestKey = $_POST['request_key'] ?? '';
    $message = $_POST['message'] ?? '';
    $selection = $_POST['customer_ids'] ?? [];

    try {
        if (!is_string($csrf) || !hash_equals($_SESSION['kh_customer_sms_csrf'], $csrf)
            || !is_string($requestKey) || !preg_match('/^[a-f0-9]{64}$/D', $requestKey)) {
            throw new DomainException('Refresh the page and try again.');
        }
        if (!$config) {
            throw new DomainException('The SMS gateway needs to be configured.');
        }
        $message = is_string($message) ? trim($message) : '';
        if ($message === '' || !mb_check_encoding($message, 'UTF-8') || mb_strlen($message, 'UTF-8') > 480) {
            throw new DomainException('Enter a message of up to 480 characters.');
        }

        if (!is_array($selection) || !$selection || count($selection) > $maxRecipients) {
            throw new DomainException('Select between 1 and ' . $maxRecipients . ' customers.');
        }
        $customerIds = [];
        foreach ($selection as $value) {
            $id = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
            if ($id === false || $id <= 0) {
                throw new DomainException('The customer selection is invalid. Refresh the page and try again.');
            }
            $customerIds[$id] = $id;
        }

        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
        $customersToMessage = prepared_statements(
            "SELECT id, name, contact FROM cashbook_customers
             WHERE book_id=? AND archived_at IS NULL AND id IN ($placeholders) ORDER BY id",
            str_repeat('i', count($customerIds) + 1), [$bookId, ...array_values($customerIds)]
        )->fetch_all(MYSQLI_ASSOC);

        $recipients = [];
        foreach ($customersToMessage as $customer) {
            $number = khCustomerSmsPhone((string) $customer['contact']);
            if ($number !== null) {
                $recipients[$number] ??= $customer;
            }
        }
        if (!$recipients) {
            throw new DomainException('Select an active customer with a valid Uganda phone number.');
        }

        $outgoing = [];
        $requiredCredits = 0;
        foreach ($recipients as $number => $customer) {
            $number = (string) $number;
            $body = $message;
            if ($marketing) {
                if (!khSmsMarketingSubscribed($businessId, $number)) {
                    throw new DomainException('A selected recipient is no longer subscribed. Refresh the list.');
                }
                $body .= "\nUnsubscribe: " . khSmsMarketingUrl($businessId, (int) $customer['id'], $number, false);
            }
            $units = khSmsSegmentCount($body);
            $outgoing[$number] = [$body, $units];
            $requiredCredits += $units;
        }
        if (khSmsBalance($businessId) < $requiredCredits) {
            throw new DomainException('This selection needs ' . $requiredCredits . ' SMS credits. Reduce the selection or request more credits.');
        }
        $counts = ['accepted' => 0, 'failed' => 0, 'unknown' => 0, 'already' => 0];
        $unsent = [];
        $noCredits = [];
        $startedAt = hrtime(true);
        foreach ($recipients as $number => $customer) {
            if (hrtime(true) - $startedAt >= 20_000_000_000) {
                $unsent[] = (string) $customer['name'] . ' (' . $number . ')';
                continue;
            }

            if ($marketing && !khSmsMarketingSubscribed($businessId, (string) $number)) {
                $unsent[] = (string) $customer['name'] . ' (unsubscribed)';
                continue;
            }
            [$body, $creditUnits] = $outgoing[$number];
            // The same submitted form can reserve each destination only once.
            $recipientKey = hash('sha256', $requestKey . ':' . $bookId . ':' . $number);
            try {
                $logId = khSmsReserve(
                    $businessId, $bookId, (int) auth()->id, $recipientKey,
                    $customer, (string) $number, $body, $creditUnits
                );
            } catch (mysqli_sql_exception $error) {
                if ($error->getCode() !== 1062) {
                    throw $error;
                }
                $counts['already']++;
                continue;
            }
            if ($logId === 0) {
                $noCredits[] = (string) $customer['name'] . ' (' . $number . ')';
                continue;
            }

            try {
                [$status, $reference] = khCustomerSmsSend($config, (string) $number, $body);
            } catch (Throwable $error) {
                error_log('KashHub customer SMS gateway error for log ' . $logId);
                [$status, $reference] = ['unknown', null];
            }
            try {
                khSmsRecordOutcome($businessId, $bookId, $logId, $status, $reference);
            } catch (Throwable $error) {
                error_log('KashHub customer SMS result could not be saved for log ' . $logId);
                $status = 'unknown';
            }
            $counts[$status]++;
        }

        $skipped = count($customerIds) - count($recipients);
        $summary = sprintf('%d accepted by the gateway, %d rejected, %d unconfirmed.', $counts['accepted'], $counts['failed'], $counts['unknown']);
        if ($skipped) {
            $summary .= ' ' . $skipped . ' skipped because of shared phone numbers or unavailable customer records.';
        }
        if ($counts['already']) {
            $summary .= ' ' . $counts['already'] . ' already submitted.';
        }
        if ($unsent) {
            $summary .= ' The gateway was slow. No attempt was made for ' . implode(', ', $unsent) . '.';
        }
        if ($noCredits) {
            $summary .= ' Credits ran out. No attempt was made for ' . implode(', ', $noCredits) . '.';
        }
        if ($counts['unknown']) {
            $summary .= ' Check unconfirmed messages with your SMS provider before sending again.';
        }
        $feedback = [$counts['accepted'] === count($customerIds) ? 'success' : 'warning', $summary];
    } catch (DomainException $error) {
        $feedback = ['warning', $error->getMessage()];
    } catch (Throwable $error) {
        error_log('KashHub customer SMS operation error code: ' . (int) $error->getCode());
        $feedback = ['danger', 'The SMS operation could not be completed. Check the message history before sending again.'];
    }
    $_SESSION['kh_customer_sms_feedback'][$bookId] = $feedback;
    header('Location: ' . $pageUrl, true, 303);
    exit;
}

$feedback = $_SESSION['kh_customer_sms_feedback'][$bookId] ?? null;
unset($_SESSION['kh_customer_sms_feedback'][$bookId]);
$customers = [];
$history = [];
$ready = true;
try {
    $balance = khSmsBalance($businessId);
    $customers = prepared_statements(
        'SELECT id, name, contact FROM cashbook_customers WHERE book_id=? AND archived_at IS NULL ORDER BY name, id',
        'i', [$bookId]
    )->fetch_all(MYSQLI_ASSOC);
    $history = prepared_statements(
        "SELECT messages.customer_name, messages.destination, messages.message, messages.status,
                messages.provider_reference, messages.created_at, report.status AS delivery_status
         FROM cashbook_customer_sms messages
         LEFT JOIN cashbook_sms_delivery_reports report ON report.match_key=
            SHA2(CONCAT(messages.provider_reference, ':', messages.destination), 256)
         WHERE messages.book_id=? ORDER BY messages.id DESC LIMIT 50",
        'i', [$bookId]
    )->fetch_all(MYSQLI_ASSOC);
} catch (Throwable $error) {
    $ready = false;
    error_log('KashHub customer SMS data error code: ' . (int) $error->getCode());
}
$customers = array_filter($customers, static fn ($customer) => khCustomerSmsPhone((string) $customer['contact']) !== null);
$inviteLinks = [];
if ($marketing && $ready) {
    try {
        $activeSubscriptions = prepared_statements(
            'SELECT phone FROM cashbook_sms_subscriptions WHERE business_id=? AND subscribed=1',
            'i', [$businessId]
        )->fetch_all(MYSQLI_ASSOC);
        $subscribedPhones = array_fill_keys(array_column($activeSubscriptions, 'phone'), true);
        $subscribers = [];
        foreach ($customers as $customer) {
            $phone = khCustomerSmsPhone((string) $customer['contact']);
            if (isset($subscribedPhones[$phone])) {
                $subscribers[] = $customer;
            } else {
                $inviteLinks[] = [$customer['name'], khSmsMarketingUrl($businessId, (int) $customer['id'], $phone, true)];
            }
        }
        $customers = $subscribers;
    } catch (Throwable $error) {
        $ready = false;
    }
}
$statusLabels = ['pending' => 'Awaiting confirmation', 'accepted' => 'Accepted by gateway',
    'failed' => 'Rejected by gateway', 'unknown' => 'Unconfirmed'];

setBook($book);
pageHeaderLevel2('Customer SMS');
?>
<style>
    .kh-sms-page { max-width: 1440px; margin-inline: auto; }
    .kh-sms-heading { display: flex; gap: 1rem; align-items: center; justify-content: space-between; flex-wrap: wrap; }
    .kh-sms-summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; }
    .kh-sms-stat { background: #fff; border: 1px solid #dce4e9; border-radius: .5rem; padding: .85rem 1rem; }
    .kh-sms-stat-credit { border-left: 4px solid #228346; }
    .kh-sms-stat strong { display: block; font-size: 1.55rem; line-height: 1.25; }
    .kh-sms-card { background: #fff; border: 1px solid #dce4e9; border-radius: .5rem; }
    .kh-sms-compose { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr); gap: 1.25rem; }
    .kh-sms-compose fieldset, .kh-sms-compose section { min-width: 0; }
    .kh-sms-recipients { max-height: 15rem; overflow-y: auto; border: 1px solid #dce4e9; border-radius: .35rem; }
    .kh-sms-recipient { cursor: pointer; padding: .55rem .7rem; border-bottom: 1px solid #e8edf0; }
    #sms-recipient-pages[hidden], .kh-sms-recipient[hidden] { display: none !important; }
    .kh-sms-recipient:last-child { border-bottom: 0; }
    .kh-sms-recipient:focus-within, .kh-sms-recipient:hover { background: #f1f8f3; }
    .kh-sms-message-cell { min-width: 14rem; max-width: 28rem; overflow-wrap: anywhere; }
    .kh-sms-reference-cell { max-width: 13rem; overflow-wrap: anywhere; }
    @media (max-width: 767.98px) {
        .kh-sms-compose { grid-template-columns: 1fr; gap: 1rem; }
        .kh-sms-stat { padding: .65rem; }
        .kh-sms-stat strong { font-size: 1.3rem; }
    }
</style>
<main class="container-fluid kh-sms-page px-3 py-4">
    <header class="kh-sms-heading mb-3">
        <div>
            <h1 class="h3 mb-1">Customer SMS</h1>
            <p class="text-muted mb-0"><?=$escape($book->name);?></p>
        </div>
        <nav class="d-flex flex-wrap" aria-label="SMS navigation">
            <a class="btn btn-sm btn-outline-secondary mr-2 mb-1" href="../../books/<?=$escape($bookUrl);?>">Back to book</a>
            <a class="btn btn-sm btn-outline-primary mb-1" href="dashboard.php?business_id=<?=$businessId;?>&amp;return_book=<?=$bookId;?>">SMS dashboard and credits</a>
        </nav>
    </header>

    <nav class="mb-3" aria-label="Message type">
        <a class="btn btn-sm btn-outline-secondary" href="<?=$escape($bookUrl);?>">Customer SMS</a>
        <a class="btn btn-sm btn-outline-success" href="<?=$escape($bookUrl . '&marketing=1');?>">Marketing SMS</a>
    </nav>
    <?php if ($marketing && $ready && $inviteLinks): ?>
        <details class="kh-sms-card p-3 mb-3">
            <summary>Subscription invitation links</summary>
            <p class="small text-muted mt-2">Share each link privately with the named customer. Invitation links expire after seven days.</p>
            <div style="max-height:14rem;overflow:auto;">
                <?php foreach ($inviteLinks as [$name, $link]): ?>
                    <label class="d-block small mb-2"><?=$escape($name);?>
                        <input class="form-control form-control-sm" readonly value="<?=$escape($link);?>">
                    </label>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
    <?php if ($ready): ?>
        <div class="kh-sms-summary mb-3">
            <div class="kh-sms-stat kh-sms-stat-credit">
                <span class="small text-muted">Available business credits</span>
                <strong><?=number_format($balance);?></strong>
            </div>
            <div class="kh-sms-stat">
                <span class="small text-muted">Customers with valid numbers</span>
                <strong><?=number_format(count($customers));?></strong>
            </div>
            <div class="kh-sms-stat">
                <span class="small text-muted">Recent SMS attempts</span>
                <strong><?=number_format(count($history));?></strong>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($feedback): ?>
        <div role="status" class="alert alert-<?=$escape($feedback[0]);?>"><?=$escape($feedback[1]);?></div>
    <?php endif; ?>
    <?php if (!$ready): ?>
        <div class="alert alert-warning">Customer SMS data is unavailable. Check that the KashHub migration has run.</div>
    <?php elseif (!$config): ?>
        <div class="alert alert-warning"><?=$escape($gatewayProblem ?? 'Configure the Educ‑Itech SMS gateway to send messages.');?></div>
    <?php elseif ($balance <= 0): ?>
        <div class="alert alert-info">This business is out of SMS credits. <a href="dashboard.php?business_id=<?=$businessId;?>&amp;return_book=<?=$bookId;?>#sms-purchase">Request SMS credits</a>.</div>
    <?php elseif (!$customers): ?>
        <div class="alert alert-info"><?=$marketing ? 'No active customers in this book have subscribed yet.' : 'Add a valid Uganda phone number to an active customer in this book.';?></div>
    <?php else: ?>
        <form id="customer-sms-form" class="kh-sms-card p-3 mb-4" method="post" action="<?=$escape($pageUrl);?>">
            <input type="hidden" name="csrf" value="<?=$escape($_SESSION['kh_customer_sms_csrf']);?>">
            <input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(32));?>">
            <h2 class="h5 mb-3"><?=$marketing ? 'Compose marketing SMS' : 'Compose SMS';?></h2>
            <?php if ($marketing): ?><p class="small text-muted">An unsubscribe link is added to each message and included in its SMS credit cost.</p><?php endif; ?>
            <div class="kh-sms-compose">
                <fieldset class="mb-0">
                    <legend class="h6">Recipients</legend>
                    <label for="sms-customer-search" class="sr-only">Search customers</label>
                    <input id="sms-customer-search" type="search" class="form-control form-control-sm mb-2" placeholder="Search by name or phone">
                    <div id="sms-customer-list" class="kh-sms-recipients">
                        <?php foreach ($customers as $customer): ?>
                            <label class="kh-sms-recipient d-block mb-0">
                                <input type="checkbox" class="mr-1" name="customer_ids[]" value="<?=(int) $customer['id'];?>">
                                <span><?=$escape($customer['name']);?></span>
                                <small class="text-muted ml-1"><?=$escape(khCustomerSmsPhone((string) $customer['contact']));?></small>
                            </label>
                        <?php endforeach; ?>
                        <p id="sms-no-results" class="text-muted p-2 mb-0" hidden>No customers match your search.</p>
                    </div>
                    <div class="d-flex align-items-center justify-content-between flex-wrap mt-2">
                        <p id="sms-recipient-range" class="small text-muted mb-1" role="status"></p>
                        <div class="btn-group btn-group-sm mb-1" id="sms-recipient-pages" role="group" aria-label="Customer list pages" hidden>
                            <button class="btn btn-outline-secondary" type="button" id="sms-recipient-previous" aria-controls="sms-customer-list">Previous</button>
                            <button class="btn btn-outline-secondary" type="button" id="sms-recipient-next" aria-controls="sms-customer-list">Next</button>
                        </div>
                    </div>
                    <p id="sms-selected-count" class="small mt-2 mb-0" aria-live="polite">0 selected</p>
                    <p class="small text-muted mb-0">A shared number receives one copy.</p>
                </fieldset>
                <section aria-labelledby="sms-message-label">
                    <label id="sms-message-label" for="sms-message" class="h6">Message</label>
                    <textarea id="sms-message" name="message" class="form-control" rows="5" maxlength="480" aria-describedby="sms-message-help" required></textarea>
                    <div class="d-flex justify-content-between flex-wrap small text-muted my-2">
                        <span id="sms-message-help">Each segment uses one credit per phone number.</span>
                        <output id="sms-character-count" for="sms-message">0 / 480 characters</output>
                    </div>
                    <button class="btn btn-success" type="submit">Send SMS</button>
                </section>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($ready): ?>
        <section class="kh-sms-card" aria-labelledby="sms-history-title">
            <header class="px-3 py-3 border-bottom">
                <h2 class="h5 mb-0" id="sms-history-title">Recent messages <small class="text-muted ml-1">Latest 50 for this book</small></h2>
            </header>
            <?php if (!$history): ?>
                <p class="text-muted p-3 mb-0">No SMS requests yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="thead-light"><tr><th scope="col">Date</th><th scope="col">Customer</th><th scope="col">Message</th><th scope="col">Status</th><th scope="col">Reference</th></tr></thead>
                        <tbody>
                            <?php foreach ($history as $entry): ?>
                                <?php
                                $deliveryStatus = $entry['status'] === 'accepted' ? $entry['delivery_status'] : null;
                                [$badge, $label] = match ($deliveryStatus ?? $entry['status']) {
                                    'delivered' => ['success', 'Delivered'],
                                    'failed' => ['danger', $deliveryStatus ? 'Delivery failed' : 'Rejected by gateway'],
                                    'accepted' => ['primary', 'Accepted by gateway'],
                                    default => ['warning', $statusLabels[$entry['status']] ?? $entry['status']],
                                };
                                ?>
                                <tr>
                                    <td class="text-nowrap"><?=$escape($entry['created_at']);?></td>
                                    <td><?=$escape($entry['customer_name']);?><small class="d-block text-muted"><?=$escape($entry['destination']);?></small></td>
                                    <td class="kh-sms-message-cell"><?=nl2br($escape($entry['message']));?></td>
                                    <td><span class="badge badge-<?=$escape($badge);?>"><?=$escape($label);?></span></td>
                                    <td class="kh-sms-reference-cell small"><?=$escape($entry['provider_reference']);?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php if ($ready && $config && $balance > 0 && $customers): ?>
<script>
(() => {
    const form = document.getElementById('customer-sms-form');
    const search = document.getElementById('sms-customer-search');
    const count = document.getElementById('sms-selected-count');
    const empty = document.getElementById('sms-no-results');
    const submit = form.querySelector('button[type="submit"]');
    const inputs = [...form.querySelectorAll('input[name="customer_ids[]"]')];
    const limit = <?=$maxRecipients;?>;
    const list = document.getElementById('sms-customer-list');
    const pagination = document.getElementById('sms-recipient-pages');
    const previous = document.getElementById('sms-recipient-previous');
    const next = document.getElementById('sms-recipient-next');
    const range = document.getElementById('sms-recipient-range');
    const rows = inputs.map(input => input.closest('label'));
    const searchText = rows.map(row => row.textContent.toLowerCase());
    const pageSize = 6;
    let page = 0;
    let matches = rows;

    const message = document.getElementById('sms-message');
    const characterCount = document.getElementById('sms-character-count');
    function updateCharacterCount() {
        characterCount.textContent = message.value.length + ' / ' + message.maxLength + ' characters';
    }
    message.addEventListener('input', updateCharacterCount);
    updateCharacterCount();

    function updateSelection() {
        const selected = inputs.filter(input => input.checked).length;
        count.textContent = selected + ' selected (maximum ' + limit + ')';
        submit.disabled = selected === 0;
        inputs.forEach(input => { input.disabled = !input.checked && selected >= limit; });
    }

    function renderRecipients() {
        const start = page * pageSize;
        const visible = new Set(matches.slice(start, start + pageSize));
        rows.forEach(row => { row.hidden = !visible.has(row); });
        empty.hidden = matches.length > 0;
        pagination.hidden = matches.length <= pageSize;
        previous.disabled = page === 0;
        next.disabled = start + pageSize >= matches.length;
        range.textContent = matches.length
            ? (start + 1) + '–' + Math.min(start + pageSize, matches.length) + ' of ' + matches.length + ' customers'
            : '';
        list.scrollTop = 0;
    }

    search.addEventListener('input', () => {
        const query = search.value.trim().toLowerCase();
        matches = rows.filter((row, index) => searchText[index].includes(query));
        page = 0;
        renderRecipients();
    });
    previous.addEventListener('click', () => {
        if (page > 0) {
            page--;
            renderRecipients();
        }
    });
    next.addEventListener('click', () => {
        if ((page + 1) * pageSize < matches.length) {
            page++;
            renderRecipients();
        }
    });
    form.addEventListener('change', updateSelection);
    form.addEventListener('submit', event => {
        const selected = inputs.filter(input => input.checked).length;
        if (!window.confirm('Send this message to ' + selected + ' selected customer(s)?')) {
            event.preventDefault();
            return;
        }
        submit.disabled = true;
        submit.textContent = 'Sending…';
    });
    updateSelection();
    renderRecipients();
})();
</script>
<?php endif; ?>
<?php pageFooterLevel2(); ?>
