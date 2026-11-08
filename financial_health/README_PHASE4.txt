KASHHUB FINANCIAL HEALTH — PHASE 4 (DRAFT SNAPSHOT REPORT)
Built on the previous Phase 3 package; retains assets, loans, equity and opening balance forms.

INSTALL
1. Back up database and existing financial_health folder.
2. Replace cashbook/financial_health with the folder in this archive.
3. No new tables required for Phase 4 if Phase 3 is installed.
4. Open financial_health/?bsid=YOUR_ENCRYPTED_BOOK_ID&tab=balance_sheet
5. Select an existing opening balance date and review the report.
6. Test CSV download, book isolation, and the reconciliation warning.

INCLUDED
- Read-only balance sheet for ONE exact opening-balance date (avoids mixed dates)
- Current assets, noncurrent assets, liabilities, recorded equity
- Unexplained difference, working capital, current ratio
- Verification status counts and supporting asset/loan schedule comparisons
- Print-friendly browser report and downloadable CSV (Excel-compatible)
- No automatic equity plugs, duplicate posting or modification of existing tables

LIMITATIONS
- This is an OPENING SNAPSHOT, not a live automatic balance sheet.
- It uses only cashbook_financial_opening_items for report amounts.
- Assets and loans registers are comparisons, not added to the statement.
- Current KashHub transactions, stock valuation, invoices, customer/creditor ledgers,
  post-opening capital, repayments and profits are NOT yet integrated into journal postings.
- A zero difference is not proof of correctness or completeness.
- The supporting loan estimate uses opening principal less repayments to the selected date;
  historical start-date semantics may differ. Review it manually.
- Test in a nonproduction book first. Live MySQL/browser tests not performed here.

NEXT PHASE: design source mapping and idempotent double-entry posting with reconciliation,
opening cutover date and account classifications before any automatic live balance sheet.
