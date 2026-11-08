PHASE 4 REPORT VISIBILITY FIX

The CSV provided for FRESHRAYS SHOP on 2026-10-01 showed only a single opening-balance row: Cash in hand, UGX 3,000,000.

The Phase 4 statement intentionally uses only cashbook_financial_opening_items with an exact as_of_date. Entries in assets, loans, and equity registers are separate and were not visible as individual rows.

This update shows those other registers in separate supporting sections, including CSV export, for the selected date cutoff. It DOES NOT add them to the statement totals or create duplicate opening balances.

If you expect other rows in the actual opening balance register, verify their book_id and as_of_date. Never modify production records solely to force the statement to balance.

Install: back up current module and database; replace financial_health/; refresh Balance Sheet and download a new CSV. No schema changes.
