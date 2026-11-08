<?php
/**
 * Phase 5E: preserve accounting audit trail on cashbook edits/deletions.
 * All functions MUST run inside the caller's existing mysqli transaction.
 * Only draft entries may be superseded; posted entries block changes.
 */
function khFhRetireDraftForSource(int $bookId, int $transactionId, int $userId, string $reason): ?int
{
    if ($bookId < 1 || $transactionId < 1 || $userId < 1 || !in_array($reason,['edit','delete'],true)) {
        throw new InvalidArgumentException('Invalid accounting revision request');
    }
    $result=prepared_statements(
        "SELECT sl.id AS link_id,sl.journal_entry_id,e.status,e.book_id AS entry_book_id "
        ."FROM cashbook_financial_source_links sl "
        ."JOIN cashbook_financial_entries e ON e.id=sl.journal_entry_id "
        ."WHERE sl.book_id=? AND sl.source_type='cashbook_transaction' AND sl.source_id=? FOR UPDATE",
        'ii',[$bookId,$transactionId]
    );
    $row=$result->fetch_assoc();
    if (!$row) return null;
    if ((int)$row['entry_book_id'] !== $bookId) throw new RuntimeException('Accounting journal book mismatch');
    if ($row['status'] !== 'draft') {
        throw new RuntimeException('This transaction has a non-draft accounting journal. Reverse it through an approved accounting workflow before editing or deleting.');
    }
    $entryId=(int)$row['journal_entry_id'];
    // Journal lines are deliberately preserved as immutable historical evidence.
    prepared_statements("UPDATE cashbook_financial_entries SET status='superseded' WHERE id=? AND book_id=? AND status='draft'",'ii',[$entryId,$bookId]);
    prepared_statements('DELETE FROM cashbook_financial_source_links WHERE id=? AND book_id=?','ii',[(int)$row['link_id'],$bookId]);
    prepared_statements(
        'INSERT INTO cashbook_financial_audit (book_id,entity_type,entity_id,action,before_json,after_json,user_id) VALUES (?,?,?,?,?,?,?)',
        'isisssi',[$bookId,'journal',$entryId,$reason==='edit'?'supersede':'delete_source',
            json_encode(['transaction_id'=>$transactionId,'journal_entry_id'=>$entryId,'status'=>'draft'],JSON_THROW_ON_ERROR),
            json_encode(['transaction_id'=>$transactionId,'journal_entry_id'=>$entryId,'status'=>'superseded','reason'=>$reason],JSON_THROW_ON_ERROR),$userId]
    );
    return $entryId;
}

/** Rebuild a new draft only for supported, verified transaction types. */
function khFhRefreshDraftAfterEdit(int $bookId,int $transactionId,int $userId): ?int
{
    require_once __DIR__.'/transaction_journal.php';
    $row=prepared_statements('SELECT type FROM cashbook_transactions WHERE book_id=? AND id=? LIMIT 1','ii',[$bookId,$transactionId])->fetch_assoc();
    if (!$row) throw new RuntimeException('Edited transaction missing before accounting refresh');
    $type=(string)$row['type'];
    if (in_array($type,['cash_sale','payment','credit_sale'],true)) return khFhDraftNewCashin($bookId,$transactionId,$userId);
    if (in_array($type,['expense','purchase','cash_purchase','borrowing','creditorPayment'],true)) return khFhDraftNewCashout($bookId,$transactionId,$userId);
    return null;
}
