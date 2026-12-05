<?php
require_once __DIR__ . '/../assets/functions.php';

$bookToken = $_GET['bkid'] ?? '';
if (!isVerified() || !is_string($bookToken) || $bookToken === '') {
    http_response_code(403);
    exit('Sign in and open an authorized book.');
}
$bookId = (int) encryptor('decrypt', $bookToken);
$book = $bookId > 0 ? bookFind($bookId) : null;
if (!$book || !khCan('transactions.create', $bookId)) {
    http_response_code(403);
    exit('You do not have permission to enter sales for this book.');
}

$salePage = true;
$bookReturnUrl = './?bkid=' . rawurlencode($bookToken);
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
            <h1 class="h3 mb-1">New multi-item sale</h1>
            <p class="text-muted mb-0"><?=htmlspecialchars((string) $book->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');?></p>
        </div>
        <a href="<?=$bookReturnUrl;?>" class="btn btn-outline-secondary">Back to book</a>
    </div>
    <?php if ($saleConfirmation): ?>
        <div class="alert alert-success" role="status">
            <strong><?=$saleConfirmation['already_saved'] ? 'Sale was already saved.' : 'Sale saved successfully.';?></strong>
            Sale #<?=(int) $saleConfirmation['batch_id'];?> &middot;
            <?=(int) $saleConfirmation['item_count'];?> <?=$saleConfirmation['item_count'] === 1 ? 'item' : 'items';?> recorded.
        </div>
    <?php endif; ?>
    <?php require __DIR__ . '/sale_panel.php'; ?>
</main>
<?php pageFooter(); ?>
