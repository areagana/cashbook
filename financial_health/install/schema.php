<?php
/**
 * KashHub Financial Health: additive-only schema definitions.
 * Paste this file's contents into assets/db_tables.php, or require it from an
 * authenticated CLI/maintenance script after loading the existing db_tables.php.
 */
function khFinancialHealthInstallTables(): void {
    $tables = [
        'cashbook_financial_assets' => [
            'book_id'=>'INT NOT NULL', 'name'=>'VARCHAR(180) NOT NULL',
            'acquired_on'=>'DATE NULL', 'purchase_cost'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'accumulated_depreciation'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'funding_source'=>'VARCHAR(40) NULL', 'notes'=>'TEXT NULL',
            'created_by'=>'INT NULL'
        ],
        'cashbook_financial_loans' => [
            'book_id'=>'INT NOT NULL', 'lender'=>'VARCHAR(180) NOT NULL',
            'principal'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'opening_principal'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'loan_date'=>'DATE NULL', 'due_date'=>'DATE NULL',
            'status'=>"VARCHAR(25) NOT NULL DEFAULT 'active'",
            'notes'=>'TEXT NULL', 'created_by'=>'INT NULL'
        ],
        'cashbook_financial_loan_payments' => [
            'book_id'=>'INT NOT NULL', 'loan_id'=>'INT NOT NULL',
            'paid_on'=>'DATE NOT NULL',
            'principal_amount'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'interest_amount'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'fees_amount'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'source_transaction_id'=>'INT NULL', 'notes'=>'TEXT NULL'
        ],
        'cashbook_financial_equity' => [
            'book_id'=>'INT NOT NULL', 'entry_date'=>'DATE NOT NULL',
            'entry_type'=>'VARCHAR(30) NOT NULL',
            'amount'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'source_transaction_id'=>'INT NULL', 'notes'=>'TEXT NULL',
            'created_by'=>'INT NULL'
        ],
        'cashbook_financial_accounts' => [
            'book_id'=>'INT NOT NULL', 'code'=>'VARCHAR(30) NOT NULL',
            'name'=>'VARCHAR(160) NOT NULL',
            'account_type'=>'VARCHAR(30) NOT NULL',
            'parent_id'=>'INT NULL', 'active'=>'TINYINT(1) NOT NULL DEFAULT 1'
        ],
        'cashbook_financial_entries' => [
            'book_id'=>'INT NOT NULL', 'entry_date'=>'DATE NOT NULL',
            'description'=>'VARCHAR(255) NULL',
            'source_type'=>'VARCHAR(70) NULL', 'source_id'=>'INT NULL',
            'status'=>"VARCHAR(25) NOT NULL DEFAULT 'draft'",
            'created_by'=>'INT NULL'
        ],
        'cashbook_financial_entry_lines' => [
            'book_id'=>'INT NOT NULL', 'entry_id'=>'INT NOT NULL',
            'account_id'=>'INT NOT NULL',
            'debit'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'credit'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'description'=>'VARCHAR(255) NULL'
        ],
        'cashbook_financial_opening_balances' => [
            'book_id'=>'INT NOT NULL', 'account_id'=>'INT NOT NULL',
            'as_of_date'=>'DATE NOT NULL',
            'debit'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'credit'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'notes'=>'TEXT NULL'
        ],
        'cashbook_financial_audit' => [
            'book_id'=>'INT NOT NULL', 'entity_type'=>'VARCHAR(30) NOT NULL',
            'entity_id'=>'INT NOT NULL', 'action'=>'VARCHAR(30) NOT NULL',
            'before_json'=>'LONGTEXT NULL', 'after_json'=>'LONGTEXT NULL',
            'user_id'=>'INT NOT NULL'
        ],
        'cashbook_financial_opening_items' => [
            'book_id'=>'INT NOT NULL','as_of_date'=>'DATE NOT NULL',
            'category'=>'VARCHAR(40) NOT NULL','description'=>'VARCHAR(180) NOT NULL',
            'amount'=>'DECIMAL(16,2) NOT NULL DEFAULT 0',
            'verification_status'=>"VARCHAR(20) NOT NULL DEFAULT 'unverified'",
            'evidence_reference'=>'VARCHAR(255) NULL','notes'=>'TEXT NULL','created_by'=>'INT NULL'
        ],
        'cashbook_financial_source_links' => [
            'book_id'=>'INT NOT NULL',
            'source_type'=>'VARCHAR(60) NOT NULL',
            'source_id'=>'INT NOT NULL',
            'classification'=>'VARCHAR(60) NOT NULL',
            'journal_entry_id'=>'INT NOT NULL',
            'linked_by'=>'INT NOT NULL',
            'linked_at'=>'DATETIME NOT NULL',
            'notes'=>'TEXT NULL'
        ],
        'cashbook_financial_periods' => [
            'book_id'=>'INT NOT NULL', 'starts_on'=>'DATE NOT NULL',
            'ends_on'=>'DATE NOT NULL',
            'status'=>"VARCHAR(25) NOT NULL DEFAULT 'open'",
            'closed_by'=>'INT NULL', 'closed_at'=>'DATETIME NULL'
        ]
    ];
    foreach ($tables as $table=>$columns) create_Table($table,$columns);
}
