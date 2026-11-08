<?php
/**
 * Phase 5A: classify an EXISTING opening cash item as owner-contributed capital.
 * Creates a balanced draft journal, without modifying cashbook transactions or
 * creating another cash/equity movement.
 */
function khFhCapitalAccount(int $bookId,string $code,string $name,string $type): int {
    $r=prepared_statements('SELECT id FROM cashbook_financial_accounts WHERE book_id=? AND code=? LIMIT 1','is',[$bookId,$code])->fetch_assoc();
    if ($r) return (int)$r['id'];
    return (int)prepared_statements(
      'INSERT INTO cashbook_financial_accounts (book_id,code,name,account_type,active) VALUES (?,?,?,?,1)',
      'isss',[$bookId,$code,$name,$type]);
}
function khFhCashCapitalLinks(int $bookId): array {
    $r=prepared_statements(
      "SELECT o.id,o.as_of_date,o.description,o.amount,l.id AS link_id,l.journal_entry_id
       FROM cashbook_financial_opening_items o
       LEFT JOIN cashbook_financial_source_links l ON l.book_id=o.book_id AND l.source_type='opening_cash' AND l.source_id=o.id
       WHERE o.book_id=? AND o.category='cash' ORDER BY o.as_of_date DESC,o.id DESC",
      'i',[$bookId]);
    $rows=[];while($x=$r->fetch_assoc())$rows[]=$x;return $rows;
}
function khFhLinkedCapitalAt(int $bookId,string $date): float {
    $r=prepared_statements(
      "SELECT COALESCE(SUM(o.amount),0) AS amount
       FROM cashbook_financial_opening_items o
       INNER JOIN cashbook_financial_source_links l ON l.book_id=o.book_id AND l.source_type='opening_cash' AND l.source_id=o.id AND l.classification='owner_capital'
       WHERE o.book_id=? AND o.as_of_date=? AND o.category='cash'",
      'is',[$bookId,$date])->fetch_assoc();
    return (float)$r['amount'];
}
