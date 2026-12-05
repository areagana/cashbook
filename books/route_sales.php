<?php
require_once __DIR__ . '/../assets/route_access.php';

function khRouteSalesOwner(object $book): bool
{
    $business = businessFindId((int) $book->business_id);
    return $business && (int) $business->user_id === (int) auth()->id;
}

function khRouteSalesUserQuery(): string
{
    return 'SELECT u.id, u.name FROM cashbook_users u
            WHERE (u.business_id=? OR EXISTS (
                SELECT 1 FROM cashbook_book_users bu WHERE bu.book_id=? AND bu.user_id=u.id
            ) OR u.id=?)';
}

function khCanRecordRouteSale(int $bookId): bool
{
    return khCanUseAssignedRoutes($bookId, 'routes.sales');
}

function khRouteSalesSelect(): string
{
    return 'SELECT r.id, r.name, r.details, m.id AS route_manager_id, m.login_user_id, COALESCE(m.login_user_id,r.sales_user_id) AS sales_user_id
            FROM cashbook_routes r LEFT JOIN cashbook_route_managers m
                ON m.id=r.managers AND m.book_id=r.book_id';
}

function khRouteSaleAssignment(int $bookId, int $routeId, int $userId): array
{
    $route = prepared_statements(
        khRouteSalesSelect() . ' WHERE r.book_id=? AND r.id=? AND COALESCE(m.login_user_id,r.sales_user_id)=? FOR UPDATE',
        'iii', [$bookId, $routeId, $userId]
    )->fetch_assoc();
    if (!$route) throw new DomainException('This route is no longer assigned to your account.');
    return $route;
}

function khRouteSaleCustomer(int $bookId, int $routeId, int $customerId): array
{
    if (!$customerId) return [];
    $customer = prepared_statements(
        'SELECT name, contact, address FROM cashbook_customers
         WHERE book_id=? AND route_id=? AND id=? AND archived_at IS NULL FOR UPDATE',
        'iii', [$bookId, $routeId, $customerId]
    )->fetch_assoc();
    if (!$customer) throw new DomainException('Select an active customer assigned to this route.');
    return $customer;
}

function khSalesPointScope(int $bookId): string
{
    $scope = khTransactionScope($bookId);
    return $scope === 'none' && khCanRecordRouteSale($bookId) ? 'own' : $scope;
}

function khSalesPointFilterOptions(int $bookId): array
{
    $options = [];
    foreach ([
        'seller' => ['user_id', 'cashbook_users', ''],
        'customer' => ['customer_id', 'cashbook_customers', ' AND entity.book_id=t.book_id'],
        'item' => ['item_id', 'cashbook_items', ' AND entity.book_id=t.book_id'],
    ] as $key => [$column, $table, $bookJoin]) {
        $options[$key] = prepared_statements(
            "SELECT DISTINCT t.$column AS id, entity.name
             FROM cashbook_transactions t
             LEFT JOIN $table entity ON entity.id=t.$column$bookJoin
             WHERE t.book_id=? AND t.type IN ('cash_sale','credit_sale') AND t.$column>0
             ORDER BY entity.name, id",
            'i', [$bookId]
        )->fetch_all(MYSQLI_ASSOC);
    }
    return $options;
}

function khSalesPointDate($value, DateTimeZone $timezone): ?DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ||
        !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
        return null;
    }
    return new DateTimeImmutable($value, $timezone);
}

function khSalesPointTransactions(
    int $bookId, int $userId, string $scope, DateTimeImmutable $from, DateTimeImmutable $through,
    string $saleType, array $filters, int $page
): array
{
    if (!in_array($scope, ['own', 'all'], true)) {
        return ['rows' => [], 'totals' => ['line_count' => 0, 'cash' => 0, 'credit' => 0], 'page' => 1, 'pages' => 1];
    }

    $amount = "ROUND(COALESCE(CASE WHEN t.type='cash_sale' THEN t.credit_amount ELSE t.debit_amount END, 0),2)";
    $where = " WHERE t.book_id=? AND t.created_at>=? AND t.created_at<?
               AND t.type IN ('cash_sale','credit_sale')";
    $types = 'iss';
    $args = [$bookId, $from->format('Y-m-d'), $through->modify('+1 day')->format('Y-m-d')];
    if ($scope === 'own') {
        $where .= ' AND t.user_id=?';
        $types .= 'i';
        $args[] = $userId;
    }
    if ($scope === 'all') {
        foreach (['seller' => 'user_id', 'customer' => 'customer_id', 'item' => 'item_id'] as $key => $column) {
            if (empty($filters[$key])) continue;
            $where .= " AND t.$column=?";
            $types .= 'i';
            $args[] = $filters[$key];
        }
    }
    if ($saleType !== '') {
        $where .= ' AND t.type=?';
        $types .= 's';
        $args[] = $saleType;
    }
    $totals = prepared_statements(
        "SELECT COUNT(*) AS line_count,
            COALESCE(SUM(CASE WHEN t.type='cash_sale' THEN $amount END),0) AS cash,
            COALESCE(SUM(CASE WHEN t.type='credit_sale' THEN $amount END),0) AS credit FROM cashbook_transactions t" . $where,
        $types, $args
    )->fetch_assoc();

    $pageSize = 100;
    $pages = max(1, (int) ceil((int) $totals['line_count'] / $pageSize));
    $page = max(1, min($page, $pages));
    $joins = ' FROM cashbook_transactions t
               LEFT JOIN cashbook_customers c ON c.id=t.customer_id AND c.book_id=t.book_id
               LEFT JOIN cashbook_users u ON u.id=t.user_id
               LEFT JOIN cashbook_sale_batch_lines l ON l.transaction_id=t.id
               LEFT JOIN cashbook_sale_batches b ON b.id=l.batch_id AND b.book_id=t.book_id AND b.user_id=t.user_id';
    $rows = prepared_statements(
        "SELECT t.id,t.user_id,t.type,t.created_at,t.details,t.quantity,c.name AS customer_name,
                COALESCE(u.name,b.seller_name) AS seller_name,b.id AS batch_id,b.route_name,b.route_id,
                $amount AS amount" . $joins . $where
        . ' ORDER BY t.created_at DESC,t.id DESC LIMIT ? OFFSET ?',
        $types . 'ii', [...$args, $pageSize, ($page - 1) * $pageSize]
    )->fetch_all(MYSQLI_ASSOC);

    return ['rows' => $rows, 'totals' => $totals, 'page' => $page, 'pages' => $pages];
}

function khSalesReceiptUrl(string $bookToken, ?int $batchId, int $transactionId = 0): string
{
    return 'sale_receipt.php?bkid=' . rawurlencode($bookToken)
        . ($batchId ? '&sale=' . $batchId : '&transaction=' . $transactionId);
}

function khRouteSaleEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
