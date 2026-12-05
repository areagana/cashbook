<?php

function khSaleCanManagePrices(int $bookId): bool
{
    return $bookId > 0 && (khIsSuperAdmin() || khCan('items.edit', $bookId) || khCan('items.manage', $bookId));
}

function khUsesProductionItems(int $bookId): bool
{
    static $settings = [];
    if ($bookId <= 0) return false;
    if (!array_key_exists($bookId, $settings)) {
        $row = prepared_statements(
            'SELECT b.*, t.type_key, t.uses_production AS business_uses_production
             FROM cashbook_books b LEFT JOIN cashbook_business_profile p ON p.id=b.business_id
             LEFT JOIN cashbook_business_types t ON t.id=p.business_type_id AND t.active=1
             WHERE b.id=?', 'i', [$bookId]
        )->fetch_assoc();
        $mode = $row['inventory_uses_production'] ?? $row['business_uses_production'] ?? null;
        $settings[$bookId] = $mode !== null
            ? (int) $mode === 1
            : ($row['type_key'] ?? '') === 'production';
    }
    return $settings[$bookId];
}

function khSaleCatalogColumns(): array
{
    $known = ['item_code', 'barcode', 'bar_code', 'code', 'sku', 'item_barcode'];
    $result = prepared_statements('SHOW COLUMNS FROM cashbook_items');
    return array_values(array_intersect($known, array_column($result->fetch_all(MYSQLI_ASSOC), 'Field')));
}

function khSaleCatalogItems(int $bookId, ?string $search = null, bool $productsOnly = false): array
{
    $identifiers = khSaleCatalogColumns();
    $fields = implode('', array_map(static fn ($field) => ", `$field`", $identifiers));
    $sql = 'SELECT id,name,units,sale_price' . $fields . ' FROM cashbook_items WHERE book_id=? AND archived_at IS NULL';
    if ($productsOnly) {
        $sql .= " AND item_kind='product'";
    }
    $args = [$bookId];
    $types = 'i';
    if ($search !== null && $search !== '') {
        $searchable = array_merge(['name'], $identifiers);
        $sql .= ' AND (' . implode(' OR ', array_map(static fn ($field) => "LOCATE(?, `$field`)>0", $searchable)) . ')';
        $args = array_merge($args, array_fill(0, count($searchable), $search));
        $types .= str_repeat('s', count($searchable));
    }
    $sql .= ' ORDER BY name,id' . ($search === null ? '' : ' LIMIT 51');
    $items = prepared_statements($sql, $types, $args)->fetch_all(MYSQLI_ASSOC);
    foreach ($items as &$item) {
        $item['identifiers'] = [];
        foreach ($identifiers as $field) {
            $value = trim((string) ($item[$field] ?? ''));
            if ($value !== '' && !in_array($value, $item['identifiers'], true)) {
                $item['identifiers'][] = $value;
            }
        }
    }
    unset($item);
    return $items;
}


function khRequireSaleItemKind(int $bookId, int $itemId, string $kind): void
{
    $item = prepared_statements(
        'SELECT item_kind FROM cashbook_items WHERE id=? AND book_id=? AND archived_at IS NULL FOR UPDATE',
        'ii', [$itemId, $bookId]
    )->fetch_assoc();
    if (!$item || (khUsesProductionItems($bookId) && $item['item_kind'] !== $kind)) {
        if (!khUsesProductionItems($bookId)) throw new DomainException('Select an active item from this book.');
        throw new DomainException($kind === 'product'
            ? 'Select an active item classified as a Product for sales.'
            : 'Select an active item classified as a Raw material for purchases.');
    }
}
