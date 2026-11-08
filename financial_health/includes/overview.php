<?php
function khFhScalar(string $sql, int $bookId): float {
    $result = prepared_statements($sql, 'i', [$bookId]);
    $row = $result->fetch_row();
    return (float)($row[0] ?? 0);
}
function khFhTableExists(string $table): bool {
    global $server;
    $stmt = $server->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $exists = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $exists > 0;
}
function khFhOverview(int $bookId): array {
    $sources = [
        'transactions'=>'cashbook_transactions',
        'purchases'=>'cashbook_purchases',
        'customers'=>'cashbook_customer_ledger',
        'creditors'=>'cashbook_creditor_ledger',
        'stock'=>'cashbook_item_stock_balances',
        'assets'=>'cashbook_financial_assets',
        'loans'=>'cashbook_financial_loans',
        'equity'=>'cashbook_financial_equity'
    ];
    $counts = [];
    foreach ($sources as $key=>$table) {
        $counts[$key] = khFhTableExists($table)
            ? (int)khFhScalar("SELECT COUNT(*) FROM `$table` WHERE book_id=?", $bookId)
            : null;
    }
    return $counts;
}
