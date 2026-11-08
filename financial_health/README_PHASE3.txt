KashHub Financial Health Phase 3 — built from your uploaded tested Phase 2 folder.

1. Back up database and files.
2. Replace cashbook/financial_health/ with the folder in this ZIP.
3. From cashbook root run: php financial_health/install/run_cli.php
4. Open Financial Health using the existing bsid URL.
5. Test Capital & Drawings and Opening Balances tabs with a test business.

Phase 2 assets, loans and repayments are retained.
Phase 3 adds owner equity entries, opening balance supporting schedule,
verification status, evidence reference, audit records and a reconciliation gap.

IMPORTANT: These are supporting schedules only. No automatic cash or stock
posting occurs. A positive/negative reconciliation gap is not plugged into
capital. Avoid entering existing transactions twice. Opening balance summary
mixes dates if you enter different dates; use one consistent opening date.

The original schema uses create_Table(), with no destructive migrations.
PHP syntax is checked, but live MySQL and browser tests are still required.
