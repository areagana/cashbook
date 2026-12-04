<?php
require_once __DIR__.'/inventory_cost_ledger.php';
function khFhValueNewSaleStock(int $bookId,int $transactionId,int $itemId,float $qty): array {
    return khFhCaptureInventoryCost($bookId,$itemId,$transactionId,'stock_out',$qty);
}
