<?php
require_once __DIR__ . '/../../assets/functions.php';
require_once __DIR__ . '/../../assets/sms_credits.php';
require_once __DIR__ . '/../../assets/sms_provider_balance.php';

if (!isVerified()) {
    http_response_code(403);
    exit('Sign in to access the SMS dashboard.');
}

$userId = (int) (auth()->id ?? 0);
$isAdmin = khIsSuperAdmin();
$roleGrants = $isAdmin ? [] : khSmsRoleGrants($userId);
$eligibleBusinesses = $isAdmin ? [] : khSmsDashboardBusinesses($userId);
$purchaseOptions = $isAdmin ? [] : khSmsPurchasingBusinesses($userId) + ($roleGrants['sms.credits.request'] ?? []);
$approvalBusinesses = $roleGrants['sms.credits.approve'] ?? [];
if ($userId <= 0 || (!$isAdmin && !$eligibleBusinesses)) {
    http_response_code(403);
    exit('You do not have access to the SMS Dashboard.');
}

$requestedBusinessId = (int) filter_var($_GET['business_id'] ?? null, FILTER_VALIDATE_INT);
if (!$isAdmin && $requestedBusinessId > 0 && !isset($eligibleBusinesses[$requestedBusinessId])) {
    http_response_code(403);
    exit('You do not have SMS dashboard access for this business.');
}

$homeBusinessId = (int) (auth()->business_id ?? 0);
$businessId = $isAdmin ? $requestedBusinessId : ($requestedBusinessId ?: (
    isset($eligibleBusinesses[$homeBusinessId]) ? $homeBusinessId : (int) array_key_first($eligibleBusinesses)
));
$selectedBusinessId = $businessId;

$returnBookId = (int) filter_var($_GET['return_book'] ?? null, FILTER_VALIDATE_INT);
$dashboardQuery = [];
if ($selectedBusinessId > 0) {
    $dashboardQuery['business_id'] = $selectedBusinessId;
}
if ($returnBookId > 0) {
    $dashboardQuery['return_book'] = $returnBookId;
}
$dashboardAction = 'dashboard.php' . ($dashboardQuery ? '?' . http_build_query($dashboardQuery) : '');

$rate = filter_var(getenv('KASHHUB_SMS_UNIT_PRICE_UGX') ?: '40', FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$paymentSettingsAvailable = true;
$paymentSettings = null;
try {
    $paymentSettings = prepared_statements(
        'SELECT mobile_money_number, recipient_name FROM cashbook_sms_payment_settings WHERE id=1'
    )->fetch_assoc();
} catch (Throwable $error) {
    $paymentSettingsAvailable = false;
    error_log('KashHub SMS payment settings unavailable, code: ' . (int) $error->getCode());
}
$mobileMoneyNumber = $paymentSettings['mobile_money_number'] ?? null;
$mobileMoneyName = $paymentSettings['recipient_name'] ?? '';
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$_SESSION['kh_sms_dashboard_csrf'] ??= bin2hex(random_bytes(32));

$balanceReviewDuration = 300;
$smsBalanceReviews = array_filter(
    $_SESSION['kh_sms_balance_reviews'] ?? [],
    static fn (array $review): bool => $review['checked_at'] >= time() - $balanceReviewDuration
);
$_SESSION['kh_sms_balance_reviews'] = $smsBalanceReviews;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $returnSection = '#sms-requests';
    try {
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || !hash_equals($_SESSION['kh_sms_dashboard_csrf'], $token)) {
            throw new DomainException('Refresh the page and try again.');
        }
        $action = $_POST['action'] ?? '';
        $rawReference = $_POST['payment_reference'] ?? '';
        $reference = is_string($rawReference) ? strtoupper(trim($rawReference)) : '';
        $validReference = preg_match('/^[A-Z0-9][A-Z0-9 ._\/-]{2,119}$/D', $reference);
        if ($action === 'save_payment_settings' && $isAdmin) {
            $returnSection = '#sms-payment-settings';
            if (!$paymentSettingsAvailable) {
                throw new DomainException('Install the SMS payment settings table before saving.');
            }

            $rawNumber = $_POST['receiving_number'] ?? '';
            $number = is_string($rawNumber) ? khCustomerSmsPhone($rawNumber) : null;
            if ($number === null || !str_starts_with($number, '2567')) {
                throw new DomainException('Enter a valid Uganda Mobile Money number, such as a number starting with 07.');
            }
            $name = $_POST['recipient_name'] ?? '';
            $name = is_string($name) ? trim($name) : '';
            if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 120) {
                throw new DomainException('Enter a recipient name of up to 120 characters.');
            }
            prepared_statements(
                'INSERT INTO cashbook_sms_payment_settings (id, mobile_money_number, recipient_name, updated_by)
                 VALUES (1, ?, ?, ?) ON DUPLICATE KEY UPDATE mobile_money_number=?, recipient_name=?, updated_by=?',
                'ssissi', [$number, $name, $userId, $number, $name, $userId]
            );
            $feedback = ['success', 'Mobile Money payment settings saved.'];
        } elseif ($action === 'purchase') {
            $shownNumber = $_POST['mobile_money_number'] ?? null;
            if ($mobileMoneyNumber === null || !is_string($shownNumber) || !hash_equals($mobileMoneyNumber, $shownNumber)) {
                throw new DomainException('The Mobile Money payment number is unavailable or changed. Refresh the form before submitting.');
            }
            $targetBusinessId = (int) filter_var($_POST['business_id'] ?? $businessId, FILTER_VALIDATE_INT);
            if ($targetBusinessId <= 0) {
                throw new DomainException('Select the business that should receive the credits.');
            }
            if (!$isAdmin && !isset($purchaseOptions[$targetBusinessId])) {
                throw new DomainException('You do not have access to purchase SMS credits for that business.');
            }
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 100000]]);
            $quotedRate = filter_var($_POST['unit_price'] ?? null, FILTER_VALIDATE_INT);
            $requestKey = $_POST['request_key'] ?? '';
            if (!$rate || $quotedRate !== $rate) {
                throw new DomainException('The SMS price is unavailable or changed. Refresh the page before submitting.');
            }
            if (!$quantity || !$validReference || !is_string($requestKey) || !preg_match('/^[a-f0-9]{64}$/D', $requestKey)) {
                throw new DomainException('Enter a valid quantity and Mobile Money transaction ID.');
            }
            $requestId = prepared_statements(
                'INSERT INTO cashbook_sms_purchases
                    (business_id, requested_by, request_key, quantity, unit_price, payment_reference)
                 SELECT id, ?, ?, ?, ?, ? FROM cashbook_business_profile WHERE id=?',
                'isiisi', [$userId, $requestKey, $quantity, $rate, $reference, $targetBusinessId]
            );
            if ($requestId <= 0) {
                throw new DomainException('The selected business could not be found.');
            }
            $dashboardQuery['business_id'] = $targetBusinessId;
            $dashboardAction = 'dashboard.php?' . http_build_query($dashboardQuery);
            // Notify only after the request is saved. Notifications use the platform gateway.
            $feedback = ['warning', 'Request saved and pending payment confirmation. The notification SMS could not be confirmed.'];
            try {
                $gateway = khCustomerSmsGatewayConfig();
                if ($gateway) {
                    $amount = number_format($quantity * $rate);
                    $notice = "KashHub SMS request #$requestId, business #$targetBusinessId: $quantity credits, UGX $amount. "
                        . "Mobile Money ID $reference. Verify payment in KashHub.";
                    [$notificationStatus] = khCustomerSmsSend($gateway, $mobileMoneyNumber, $notice);
                    if ($notificationStatus === 'accepted') {
                        $feedback = ['success', 'Request saved and pending payment confirmation. The gateway accepted the notification SMS.'];
                    } elseif ($notificationStatus === 'failed') {
                        $feedback = ['warning', 'Request saved and pending payment confirmation. The gateway rejected the notification SMS.'];
                    }
                }
            } catch (Throwable $error) {
                error_log('KashHub SMS purchase notification error for request ' . $requestId);
            }
        } elseif (($isAdmin || $approvalBusinesses) && in_array($action, ['approve', 'reject'], true)) {
            $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$requestId || $requestId <= 0) {
                throw new DomainException('Select a valid purchase request.');
            }
            if ($action === 'approve') {
                if (!$validReference || ($_POST['payment_verified'] ?? '') !== '1') {
                    throw new DomainException('Confirm the payment amount and enter its verified Mobile Money transaction ID before approving.');
                }
                $reviewToken = $_POST['balance_review'] ?? null;
                $review = $smsBalanceReviews[$requestId] ?? null;
                if (!$review || $review['user_id'] !== $userId || !is_string($reviewToken)
                    || !hash_equals($review['token'], $reviewToken)) {
                    throw new DomainException('Open Review request to check the current EgoSMS balance before approving.');
                }
            }
            $rawReason = $_POST['rejection_reason'] ?? '';
            khSmsReviewPurchase($requestId, $userId, $action, $reference, is_string($rawReason) ? $rawReason : '');
            unset($_SESSION['kh_sms_balance_reviews'][$requestId]);
            $feedback = ['success', $action === 'approve' ? 'Payment confirmed and SMS credits allocated.' : 'Purchase request rejected.'];
        } else {
            throw new DomainException('This purchase action is unavailable to your account.');
        }
    } catch (DomainException $error) {
        $feedback = ['warning', $error->getMessage()];
    } catch (Throwable $error) {
        error_log('KashHub SMS purchases error code: ' . (int) $error->getCode());
        $feedback = (int) $error->getCode() === 1062
            ? ['warning', 'This request or Mobile Money transaction ID has already been used.']
            : ['danger', 'The purchase action could not be completed.'];
    }
    $_SESSION['kh_sms_dashboard_feedback'] = $feedback;
    header('Location: ' . $dashboardAction . $returnSection, true, 303);
    exit;
}

$feedback = $_SESSION['kh_sms_dashboard_feedback'] ?? null;
unset($_SESSION['kh_sms_dashboard_feedback']);
$ready = false;
$totals = array_fill_keys(['balance', 'sent', 'delivered', 'failed', 'awaiting', 'credits_used'], 0);
try {
    $businesses = prepared_statements(
        "SELECT business.id, business.name, COALESCE(wallet.balance, 0) AS balance,
            COALESCE(stats.sent, 0) AS sent, COALESCE(stats.delivered, 0) AS delivered,
            COALESCE(stats.failed, 0) AS failed, COALESCE(stats.awaiting, 0) AS awaiting,
            COALESCE(stats.credits_used, 0) AS credits_used
         FROM cashbook_business_profile business
         LEFT JOIN cashbook_sms_wallets wallet ON wallet.id=business.id
         LEFT JOIN (
             SELECT books.business_id,
                SUM(messages.status='accepted') AS sent,
                SUM(messages.status='accepted' AND COALESCE(report.status, '')='delivered') AS delivered,
                SUM(messages.status='failed' OR
                    (messages.status='accepted' AND COALESCE(report.status, '')='failed')) AS failed,
                SUM(messages.status IN ('pending','unknown') OR
                    (messages.status='accepted' AND report.id IS NULL)) AS awaiting,
                SUM(CASE WHEN messages.status='failed' THEN 0 ELSE messages.credit_units END) AS credits_used
             FROM cashbook_customer_sms messages
             INNER JOIN cashbook_books books ON books.id=messages.book_id
             LEFT JOIN cashbook_sms_delivery_reports report ON report.match_key=
                SHA2(CONCAT(messages.provider_reference, ':', messages.destination), 256)
             WHERE (?=0 OR books.business_id=?)
             GROUP BY books.business_id
         ) stats ON stats.business_id=business.id
         WHERE (?=0 OR business.id=?) ORDER BY business.name, business.id",
        'iiii', [$isAdmin ? 0 : $businessId, $businessId, $isAdmin ? 0 : $businessId, $businessId]
    )->fetch_all(MYSQLI_ASSOC);

    if ($isAdmin) {
        $purchaseOptions = $businesses;
    }
    foreach ($businesses as $row) {
        foreach ($totals as $key => $value) {
            $totals[$key] += (int) $row[$key];
        }
    }
    $purchases = prepared_statements(
        "SELECT p.*, business.name AS business_name FROM cashbook_sms_purchases p
         INNER JOIN cashbook_business_profile business ON business.id=p.business_id
         WHERE (?=0 OR p.business_id=?)
         ORDER BY (p.status='pending') DESC, p.id DESC", 'ii',
        [$isAdmin ? 0 : $businessId, $businessId]
    )->fetch_all(MYSQLI_ASSOC);
    $ready = true;
} catch (Throwable $error) {
    error_log('KashHub SMS dashboard error code: ' . (int) $error->getCode());
}
$sendBooks = [];
$walletsToShow = [];
$preferredBook = null;
$sendBooksAvailable = true;
if ($ready) {
    foreach ($businesses as $row) {
        if ((int) $row['balance'] > 0 || (int) $row['id'] === $selectedBusinessId) {
            $walletsToShow[] = $row;
        }
    }

    try {
        $sendBooks = prepared_statements(
            'SELECT book.id, book.name, business.id AS business_id, business.name AS business_name,
                    business.user_id AS owner_id, COALESCE(wallet.balance, 0) AS balance
             FROM cashbook_books book
             INNER JOIN cashbook_business_profile business ON business.id=book.business_id
             LEFT JOIN cashbook_sms_wallets wallet ON wallet.id=business.id
             WHERE (?=1 OR business.user_id=? OR EXISTS (
                 SELECT 1 FROM cashbook_book_users access_book WHERE access_book.book_id=book.id AND access_book.user_id=?
             )) AND (book.archived_at IS NULL OR book.id=?)
               AND (?=0 OR business.id=?)
             ORDER BY (book.id=?) DESC, (business.id=?) DESC, business.name, business.id, book.name, book.id',
            'iiiiiiii', [(int) $isAdmin, $userId, $userId, $returnBookId, $isAdmin ? 0 : $businessId,
                $businessId, $returnBookId, $businessId]
        )->fetch_all(MYSQLI_ASSOC);
        if (!$isAdmin) {
            $sendBusinesses = $roleGrants['sms.send'] ?? [];
            $sendBooks = array_values(array_filter($sendBooks, static fn (array $book): bool =>
                (int) $book['owner_id'] === $userId || isset($sendBusinesses[(int) $book['business_id']])
            ));
        }
        if ($sendBooks) {
            $preferredBook = $sendBooks[0];
        }
    } catch (Throwable $error) {
        $sendBooksAvailable = false;
        error_log('KashHub SMS sending navigation unavailable, code: ' . (int) $error->getCode());
    }
}
$activeReview = null;
$reviewIssue = '';
$providerBalance = null;
$balanceReview = null;
$reviewId = (int) filter_var($_GET['review_request'] ?? null, FILTER_VALIDATE_INT);
if ($ready && $reviewId > 0 && ($isAdmin || $approvalBusinesses)) {
    foreach ($purchases as $purchase) {
        if ((int) $purchase['id'] === $reviewId && $purchase['status'] === 'pending'
            && ($isAdmin || isset($approvalBusinesses[(int) $purchase['business_id']]))) {
            $activeReview = $purchase;
            break;
        }
    }

    if (!$activeReview) {
        $reviewIssue = 'This pending request is unavailable for review.';
    } else {
        unset($_SESSION['kh_sms_balance_reviews'][$reviewId]);
        try {
            $providerBalance = khSmsFetchProviderBalance();
            $balanceReview = [
                'checked_at' => time(),
                'token' => bin2hex(random_bytes(32)),
                'user_id' => $userId,
            ];
            $_SESSION['kh_sms_balance_reviews'][$reviewId] = $balanceReview;
            $_SESSION['kh_sms_balance_reviews'] = array_slice($_SESSION['kh_sms_balance_reviews'], -20, null, true);
        } catch (Throwable $error) {
            $reviewIssue = 'EgoSMS balance unavailable. Refresh the check before confirming payment.';
            error_log('KashHub EgoSMS balance lookup failed, code: ' . (int) $error->getCode());
        }
    }
}
$csrf = $escape($_SESSION['kh_sms_dashboard_csrf']);
pageHeaderLevel2('SMS Dashboard');
?>
<style>
    .kh-sms-dialog {
        position: fixed;
        inset: 0;
        margin: auto;
        width: min(38rem, calc(100% - 2rem));
        height: fit-content;
        max-height: calc(100% - 2rem);
        overflow: auto;
    }
    .kh-sms-dialog::backdrop { background: rgba(21, 33, 40, .5); }
</style>
<main class="container-fluid px-3 py-4">
    <a class="btn btn-outline-secondary mb-3" href="../../business/">Back to Business Home</a>
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
        <h1 class="h3 mb-1">SMS Dashboard</h1>
        <div class="d-flex flex-wrap">
            <?php if ($ready && $isAdmin && $paymentSettingsAvailable): ?>
                <button class="btn btn-outline-primary mr-2 mb-1" id="sms-payment-settings" type="button"
                        aria-haspopup="dialog" aria-controls="sms-payment-dialog">
                    Update recipient details
                </button>
            <?php endif; ?>
            <?php if ($ready && $rate && $mobileMoneyNumber && $purchaseOptions): ?>
                <button class="btn btn-success mb-1" id="sms-purchase" type="button" aria-haspopup="dialog" aria-controls="sms-purchase-dialog">
                    Request SMS credits
                </button>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!$isAdmin && count($eligibleBusinesses) > 1): ?>
        <form class="form-inline mb-2" method="get" action="dashboard.php">
            <label class="mr-2" for="sms-view-business">View business</label>
            <select class="form-control mr-2" id="sms-view-business" name="business_id">
                <?php foreach ($eligibleBusinesses as $option): ?>
                    <option value="<?=(int) $option['id'];?>" <?= (int) $option['id'] === $businessId ? 'selected' : ''; ?>>
                        <?=$escape($option['name']);?> · ID <?=(int) $option['id'];?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-outline-primary">View</button>
        </form>
    <?php endif; ?>
    <p class="text-muted"><?=$escape($isAdmin ? 'All businesses · All time' : ($eligibleBusinesses[$businessId]['name'] ?? '') . ' · All time');?></p>
    <?php if ($feedback): ?>
        <div role="status" class="alert alert-<?=$escape($feedback[0]);?>"><?=$escape($feedback[1]);?></div>
    <?php endif; ?>
    <?php if (!$ready): ?>
        <div class="alert alert-warning">SMS dashboard data is unavailable. Check that the migration has run.</div>
    <?php else: ?>
        <?php $labels = ['balance' => $isAdmin ? 'Available credits across all businesses' : 'Available SMS credits', 'sent' => 'Accepted by gateway', 'delivered' => 'Delivered',
            'failed' => 'Failed', 'awaiting' => 'Awaiting confirmation', 'credits_used' => 'Credits used or reserved']; ?>
        <div class="row">
            <?php foreach ($labels as $key => $label): ?>
                <div class="col-6 col-md-4 col-xl-2 mb-3">
                    <div class="card card-body h-100">
                        <span class="text-muted small"><?=$escape($label);?></span>
                        <strong class="h4 mb-0"><?=number_format($totals[$key]);?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="row">
            <div class="col-lg-6 mb-3">
                <section class="card card-body h-100" aria-labelledby="sms-credit-balances">
                    <h2 class="h5" id="sms-credit-balances">Available credits by business</h2>
                    <?php if (!$walletsToShow): ?>
                        <p class="text-muted mb-0">No businesses currently have available SMS credits.</p>
                    <?php else: ?>
                        <ul class="list-group list-group-flush">
                            <?php foreach ($walletsToShow as $wallet): ?>
                                <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
                                    <span><?=$escape($wallet['name']);?> · ID <?=(int) $wallet['id'];?></span>
                                    <strong><?=number_format((int) $wallet['balance']);?></strong>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($isAdmin): ?><a class="mt-2" href="#sms-business-activity">View all business balances</a><?php endif; ?>
                </section>
            </div>
            <div class="col-lg-6 mb-3">
                <section class="card card-body h-100" aria-labelledby="sms-send-heading">
                    <h2 class="h5" id="sms-send-heading">Send Customer SMS</h2>
                    <?php if (!$sendBooksAvailable): ?>
                        <p class="text-muted mb-0">The book list is temporarily unavailable.</p>
                    <?php elseif (!$preferredBook): ?>
                        <p class="text-muted mb-0">No books are available to send SMS from in this view.</p>
                    <?php else: ?>
                        <?php if ((int) $preferredBook['id'] === $returnBookId || count($sendBooks) === 1): ?>
                            <p class="mb-2">
                                <?=$escape($preferredBook['business_name']);?> · <?=$escape($preferredBook['name']);?>
                                · <strong><?=number_format((int) $preferredBook['balance']);?> credits</strong>
                            </p>
                            <a class="btn btn-success align-self-start mb-2"
                               href="./?bkid=<?=rawurlencode(encryptor('encrypt', $preferredBook['id']));?>">
                                <?= (int) $preferredBook['id'] === $returnBookId ? 'Back to Customer SMS' : 'Open Customer SMS'; ?>
                            </a>
                        <?php endif; ?>
                        <?php if (count($sendBooks) > 1): ?>
                            <form class="mt-2" method="get" action="./">
                                <label for="sms-send-book">Choose a book</label>
                                <select class="form-control mb-2" id="sms-send-book" name="bkid" required>
                                    <?php foreach ($sendBooks as $bookOption): ?>
                                        <option value="<?=$escape(encryptor('encrypt', $bookOption['id']));?>">
                                            <?=$escape($bookOption['business_name']);?> (ID <?=(int) $bookOption['business_id'];?>)
                                            · <?=$escape($bookOption['name']);?>
                                            · <?=number_format((int) $bookOption['balance']);?> credits
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-outline-success">Open selected book</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </div>
        </div>
        <p class="small text-muted">Delivery totals update when EgoSMS reports a handset outcome. Failed includes gateway rejections and confirmed delivery failures.</p>
        <?php if ($isAdmin && $paymentSettingsAvailable): ?>
            <dialog id="sms-payment-dialog" class="kh-sms-dialog border-0 rounded shadow p-0" aria-labelledby="sms-payment-title">
                <header class="px-3 py-3 border-bottom">
                    <h2 class="h5 mb-0" id="sms-payment-title">Update Mobile Money recipient</h2>
                </header>
                <form class="p-3" method="post" action="<?=$escape($dashboardAction);?>">
                    <input type="hidden" name="csrf" value="<?=$csrf;?>">
                    <input type="hidden" name="action" value="save_payment_settings">
                    <div class="row">
                        <div class="col-md-5 form-group">
                            <label for="sms-receiving-number">Receiving number</label>
                            <input class="form-control" id="sms-receiving-number" name="receiving_number" type="tel"
                                   maxlength="25" value="<?=$mobileMoneyNumber ? '+' . $escape($mobileMoneyNumber) : '';?>" required>
                        </div>
                        <div class="col-md-7 form-group">
                            <label for="sms-recipient-name">Registered recipient name (optional)</label>
                            <input class="form-control" id="sms-recipient-name" name="recipient_name"
                                   maxlength="120" value="<?=$escape($mobileMoneyName);?>">
                        </div>
                    </div>
                    <p class="small text-muted">Purchasers pay this number. It also receives SMS alerts for new purchase requests.</p>
                    <div class="d-flex flex-wrap justify-content-end border-top pt-3">
                        <button type="button" class="btn btn-outline-secondary mr-2 mb-1" id="sms-payment-cancel">Cancel</button>
                        <button type="submit" class="btn btn-primary mb-1">Save recipient details</button>
                    </div>
                </form>
            </dialog>
            <script>
                (() => {
                    const dialog = document.getElementById('sms-payment-dialog');
                    const button = document.getElementById('sms-payment-settings');
                    const cancel = document.getElementById('sms-payment-cancel');
                    button.addEventListener('click', () => {
                        if (!dialog.open) dialog.showModal();
                    });
                    cancel.addEventListener('click', () => dialog.close());
                })();
            </script>
        <?php elseif ($isAdmin): ?>
            <p class="alert alert-warning" id="sms-payment-settings">Install the SMS payment settings table before configuring the receiving number.</p>
        <?php endif; ?>
        <?php if ($rate && $mobileMoneyNumber && $purchaseOptions): ?>
            <dialog id="sms-purchase-dialog" class="kh-sms-dialog border-0 rounded shadow p-0" aria-labelledby="sms-purchase-title">
                <header class="px-3 py-3 border-bottom">
                    <h2 class="h5 mb-0" id="sms-purchase-title">Request SMS credits</h2>
                </header>
                <form class="p-3" method="post" action="<?=$escape($dashboardAction);?>">
                    <div class="border rounded bg-light p-3 mb-3">
                        <p class="mb-1"><strong>SMS rate</strong> · UGX <?=number_format($rate);?> per SMS segment</p>
                        <p class="mb-1"><strong>Pay by Mobile Money</strong> · +<?=$escape($mobileMoneyNumber);?>
                            <?php if ($mobileMoneyName !== ''): ?> · <?=$escape($mobileMoneyName);?><?php endif; ?>
                        </p>
                        <p class="small text-muted mb-0">Enter the amount of credits below, pay the total shown, then copy the transaction ID from your Mobile Money confirmation.</p>
                    </div>
                    <input type="hidden" name="mobile_money_number" value="<?=$escape($mobileMoneyNumber);?>">
                    <input type="hidden" name="csrf" value="<?=$csrf;?>">
                    <input type="hidden" name="action" value="purchase">
                    <input type="hidden" name="unit_price" value="<?=$rate;?>">
                    <input type="hidden" name="request_key" value="<?=bin2hex(random_bytes(32));?>">
                    <?php if ($isAdmin || count($purchaseOptions) > 1 || !isset($purchaseOptions[$businessId])): ?>
                        <div class="form-group">
                            <label for="sms-purchase-business">Business receiving the credits</label>
                            <select class="form-control" name="business_id" id="sms-purchase-business" required>
                                <option value="">Select a business</option>
                                <?php foreach ($purchaseOptions as $option): ?>
                                    <option value="<?=(int) $option['id'];?>" <?= (int) $option['id'] === $selectedBusinessId ? 'selected' : ''; ?>>
                                        <?=$escape($option['name']);?> · ID <?=(int) $option['id'];?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php else: ?>
                        <input type="hidden" name="business_id" value="<?=$businessId;?>">
                    <?php endif; ?>
                    <div class="row">
                        <div class="col-sm-4 form-group">
                            <label for="sms-quantity">SMS credits</label>
                            <input class="form-control" type="number" name="quantity" id="sms-quantity" min="1" max="100000" step="1" required>
                        </div>
                        <div class="col-sm-8 form-group">
                            <label for="sms-payment-reference">Mobile Money transaction ID</label>
                            <input class="form-control" name="payment_reference" id="sms-payment-reference" autocomplete="off" maxlength="120" required>
                        </div>
                    </div>
                    <p aria-live="polite" id="sms-purchase-total">Total payable · UGX 0</p>
                    <div class="d-flex flex-wrap justify-content-end border-top pt-3">
                        <button class="btn btn-outline-secondary mr-2 mb-1" id="sms-purchase-cancel" type="button">Cancel</button>
                        <button class="btn btn-success mb-1" type="submit">Submit purchase request</button>
                    </div>
                </form>
            </dialog>
            <script>
                (() => {
                    const button = document.getElementById('sms-purchase');
                    const dialog = document.getElementById('sms-purchase-dialog');
                    const quantity = document.getElementById('sms-quantity');
                    const total = document.getElementById('sms-purchase-total');

                    function openPurchase() {
                        if (!dialog.open) dialog.showModal();
                    }

                    button.addEventListener('click', openPurchase);
                    document.getElementById('sms-purchase-cancel').addEventListener('click', () => dialog.close());
                    quantity.addEventListener('input', () => {
                        total.textContent =
                            'Total payable · UGX ' + ((Number(quantity.value) || 0) * <?=$rate;?>).toLocaleString('en-UG');
                    });

                    // The purchase link on Customer SMS opens the same dialog.
                    const openFromPurchaseLink = () => {
                        if (window.location.hash === '#sms-purchase') openPurchase();
                    };
                    window.addEventListener('hashchange', openFromPurchaseLink);
                    openFromPurchaseLink();
                })();
            </script>
        <?php elseif ($purchaseOptions && (!$rate || !$mobileMoneyNumber)): ?>
            <div class="alert alert-warning" id="sms-purchase">SMS purchases are unavailable until the payment number and rate are configured. Contact your superadmin.</div>
        <?php elseif ($isAdmin): ?>
            <div class="alert alert-info" id="sms-purchase">Create a business profile before requesting credits.</div>
        <?php else: ?>
            <div class="alert alert-info" id="sms-purchase">Your account can’t submit SMS credit requests.</div>
        <?php endif; ?>

        <h2 class="h5" id="sms-requests">Purchase requests</h2>
        <?php if ($reviewId > 0 && ($activeReview || $reviewIssue !== '')): ?>
            <section class="card card-body mb-3" id="sms-purchase-review" aria-labelledby="sms-review-title">
                <div class="d-flex flex-wrap align-items-center justify-content-between mb-2">
                    <h3 class="h6 mb-1" id="sms-review-title">Review request #<?=$reviewId;?></h3>
                    <a class="btn btn-sm btn-outline-secondary mb-1" href="<?=$escape($dashboardAction);?>#sms-requests">Close review</a>
                </div>
                <?php if ($activeReview): ?>
                    <p class="mb-2">
                        <strong><?=$escape($activeReview['business_name']);?></strong>
                        · <?=number_format((int) $activeReview['quantity']);?> requested credits
                        · UGX <?=number_format((int) $activeReview['quantity'] * (int) $activeReview['unit_price']);?>
                    </p>
                    <div class="border rounded bg-light p-3 mb-3">
                        <div class="small text-muted">EgoSMS provider wallet balance</div>
                        <?php if ($providerBalance !== null): ?>
                            <strong class="h4"><?=rtrim(rtrim(number_format($providerBalance, 4, '.', ','), '0'), '.');?></strong>
                            <p class="small text-muted mb-0">Checked <?=date('H:i:s', $balanceReview['checked_at']);?>. This is the provider wallet balance in provider units. Confirm payment within five minutes or refresh the balance.</p>
                        <?php else: ?>
                            <p class="text-warning mb-0"><?=$escape($reviewIssue);?></p>
                        <?php endif; ?>
                        <a class="btn btn-sm btn-outline-secondary mt-2" href="<?=$escape('dashboard.php?' . http_build_query($dashboardQuery + ['review_request' => $reviewId]));?>#sms-purchase-review">Refresh provider balance</a>
                    </div>
                    <?php if ($balanceReview): ?>
                        <form method="post" action="<?=$escape($dashboardAction);?>" class="mb-3">
                            <input type="hidden" name="csrf" value="<?=$csrf;?>">
                            <input type="hidden" name="action" value="approve">
                            <input type="hidden" name="request_id" value="<?=$reviewId;?>">
                            <input type="hidden" name="balance_review" value="<?=$escape($balanceReview['token']);?>">
                            <label class="mb-2">Verified transaction ID
                                <input class="form-control form-control-sm" name="payment_reference" maxlength="120" required>
                            </label>
                            <label class="d-block"><input type="checkbox" name="payment_verified" value="1" required>
                                I verified this payment and amount
                            </label>
                            <button type="submit" class="btn btn-sm btn-success">Confirm payment and allocate</button>
                        </form>
                    <?php endif; ?>
                    <details>
                        <summary class="text-danger">Reject request</summary>
                        <form method="post" action="<?=$escape($dashboardAction);?>" class="mt-2">
                            <input type="hidden" name="csrf" value="<?=$csrf;?>">
                            <input type="hidden" name="action" value="reject">
                            <input type="hidden" name="request_id" value="<?=$reviewId;?>">
                            <div class="form-group">
                                <label for="sms-rejection-reason">Reason for rejection</label>
                                <textarea class="form-control" name="rejection_reason" id="sms-rejection-reason" rows="3"
                                          maxlength="500" required aria-describedby="sms-rejection-help"></textarea>
                                <small class="form-text text-muted" id="sms-rejection-help">The requesting business will see this reason in its SMS purchase history.</small>
                            </div>
                            <button type="submit" class="btn btn-sm btn-danger">Confirm rejection</button>
                        </form>
                    </details>
                <?php else: ?>
                    <p class="text-muted mb-0"><?=$escape($reviewIssue);?></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <?php if (!$purchases): ?><p class="text-muted">No purchase requests yet.</p><?php else: ?>
            <div class="table-responsive">
                <table class="table table-bordered bg-white">
                    <thead><tr><th>Requested</th><?php if ($isAdmin): ?><th>Business</th><?php endif; ?>
                        <th>Credits</th><th>Amount (UGX)</th><th>Mobile Money transaction ID</th><th>Status</th>
                        <?php if ($isAdmin || isset($approvalBusinesses[$businessId])): ?><th>Review</th><?php endif; ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($purchases as $request): ?>
                            <tr>
                                <td><?=$escape($request['created_at']);?></td>
                                <?php if ($isAdmin): ?><td><?=$escape($request['business_name']);?> · ID <?=(int) $request['business_id'];?></td><?php endif; ?>
                                <td><?=number_format((int) $request['quantity']);?></td>
                                <td><?=number_format((int) $request['quantity'] * (int) $request['unit_price']);?></td>
                                <td><?=$escape($request['payment_reference']);?></td>
                                <td><?=$escape(ucfirst($request['status']));?>
                                    <?php if ($request['status'] === 'rejected' && ($request['rejection_reason'] ?? '') !== ''): ?>
                                        <div class="small mt-1" style="overflow-wrap: anywhere;">
                                            <strong>Reason</strong><br><?=nl2br($escape($request['rejection_reason']));?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($request['reviewed_at']): ?><small class="d-block"><?=$escape($request['reviewed_at']);?></small><?php endif; ?>
                                </td>
                                <?php if ($isAdmin || isset($approvalBusinesses[(int) $request['business_id']])): ?>
                                    <td>
                                        <?php if ($request['status'] === 'pending'): ?>
                                            <a class="btn btn-sm btn-outline-primary"
                                               href="<?=$escape('dashboard.php?' . http_build_query($dashboardQuery + ['review_request' => (int) $request['id']]));?>#sms-purchase-review">
                                                Review request
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
            <?php if ($isAdmin): ?>
            <h2 class="h5" id="sms-business-activity">Activity by business</h2>
            <div class="table-responsive mb-4">
                <table class="table table-bordered bg-white">
                    <thead><tr><th>Business</th><?php foreach ($labels as $label): ?><th><?=$escape($label);?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                        <?php foreach ($businesses as $row): ?>
                            <tr><td><?=$escape($row['name']);?> · ID <?=(int) $row['id'];?></td><?php foreach ($labels as $key => $label): ?>
                                <td><?=number_format((int) $row[$key]);?></td>
                            <?php endforeach; ?></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    <?php endif; ?>
</main>
<?php pageFooterLevel2(); ?>
