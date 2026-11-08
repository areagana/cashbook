<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__.'/../../assets/db_tables.php';
require_once __DIR__.'/schema.php';
khFinancialHealthInstallTables();
// Unique source linkage prevents duplicate journals even under concurrent requests.
$index = $server->query("SHOW INDEX FROM cashbook_financial_source_links WHERE Key_name='uq_fh_source_link'");
if (!$index || !$index->num_rows) {
    $server->query("ALTER TABLE cashbook_financial_source_links ADD UNIQUE KEY uq_fh_source_link (book_id,source_type,source_id)");
}
echo "Financial Health tables checked/created. Review schema before enabling production.\n";
