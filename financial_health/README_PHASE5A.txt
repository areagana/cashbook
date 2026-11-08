KASHHUB FINANCIAL HEALTH — PHASE 5A: CASH CAPITAL SOURCE LINKING
Incremental extension of Phase 4 visibility-fix ZIP.

INSTALL
1. BACK UP DATABASE and current financial_health folder.
2. Replace financial_health folder with this ZIP's financial_health folder.
3. Run from cashbook root:
   C:\xampp\php\php.exe financial_health\install\run_cli.php
   (Installer uses your existing assets/db_tables.php and create_Table.)
4. Open financial_health/?bsid=YOUR_ENCRYPTED_BOOK_ID&tab=capital_links
5. Check an existing opening CASH entry that came from personal funds, then classify it.
6. Review the Balance Sheet tab and CSV reconciliation preview.

DESIGN
- Existing opening cash is the source. No duplicate cash or equity register row.
- Balanced draft journal: debit Cash (1000), credit Owner Capital (3000).
- Source link stores book, source type, source id, classification, draft journal id.
- Unique (book_id, source_type, source_id) index prevents duplicate source linking.
- Requires owner/partner/superadmin access and valid CSRF token.
- Source row locked during posting; operations wrapped in MySQL transaction.
- Audit record created.
- Balance Sheet and CSV show linked capital as a separate DRAFT reconciliation
  preview; original reported totals are not silently altered.
- Existing cashbook_transactions, invoices, purchases, loans, equity records,
  stock and opening balances remain unchanged.

IMPORTANT LIMITATIONS
- This phase classifies ONLY cash in cashbook_financial_opening_items.
- This is not automatic live transaction posting.
- Draft journals must NOT be treated as posted movements.
- If recorded opening equity already includes the contribution, do not add the
  linked capital again. The preview explicitly warns about this.
- Further source mapping (actual cashbook transaction IDs, loans, drawings,
  customer collections, stock purchases) requires verifying original
  transaction schemas and sign conventions before integration.
- Back up and test in a nonproduction business book first.
- PHP syntax checked; live MySQL and browser tests not performed.
