<?php

return [
    'icici_automatic_brs' => env('ICICI_AUTOMATIC_BRS', true),
    'sbi_automatic_brs' => env('SBI_AUTOMATIC_BRS', true),
    // Set BRS_ROUNDING_TOLERANCE=0.00 in .env for strict zero-variance paise conservation.
    'brs_rounding_tolerance' => env('BRS_ROUNDING_TOLERANCE', '1.00'),
    // Set BRS_REQUIRE_MAKER_CHECKER=true in .env to enforce four-eyes separation (maker != approver).
    'brs_require_maker_checker' => env('BRS_REQUIRE_MAKER_CHECKER', env('APP_ENV', 'production') === 'production'),
    // Set BRS_REQUIRE_STEP_UP=true in .env to require recent password confirmation on bulk approve/unmatch.
    'brs_require_step_up' => env('BRS_REQUIRE_STEP_UP', env('APP_ENV', 'production') === 'production'),
    // Set BRS_BLOCK_OVERLAPS=true in .env to block cross-session double-clearing outright.
    'brs_block_overlaps' => env('BRS_BLOCK_OVERLAPS', env('APP_ENV', 'production') === 'production'),
    /*
    |--------------------------------------------------------------------------
    | Bank File Paths Configuration
    |--------------------------------------------------------------------------
    | Define all paths for bank file processing and storage
    |
    */

    'inbox' => env('BANK_INBOX_PATH', 'app/bank_files/inbox'),
    'processed' => env('BANK_PROCESSED_PATH', 'app/bank_files/processed'),
    'rejected' => env('BANK_REJECTED_PATH', 'app/bank_files/rejected'),
    'auto_import' => [
        'icici_inbox' => env('ICICI_AUTO_INBOX_PATH', 'app/bank_files/auto/icici/inbox'),
        'sbi_inbox' => env('SBI_AUTO_INBOX_PATH', 'app/bank_files/auto/sbi/inbox'),
        'processed' => env('BANK_AUTO_PROCESSED_PATH', 'app/bank_files/auto/processed'),
        'rejected' => env('BANK_AUTO_REJECTED_PATH', 'app/bank_files/auto/rejected'),
    ],
    'statements' => [
        'icici_inbox' => env('STATEMENTS_ICICI_INBOX_PATH', 'app/bank_statements/icici/inbox'),
        'sbi_inbox' => env('STATEMENTS_SBI_INBOX_PATH', 'app/bank_statements/sbi/inbox'),
        'processed' => env('STATEMENTS_PROCESSED_PATH', 'app/bank_statements/processed'),
        'rejected' => env('STATEMENTS_REJECTED_PATH', 'app/bank_statements/rejected'),
        'date_tolerance' => (int) env('STATEMENTS_AUTO_DATE_TOLERANCE', 3),
    ],
    'erp_brs' => [
        'mapping_inbox' => env('ERP_BRS_MAPPING_INBOX_PATH', 'app/erp_brs/mapping/inbox'),
        'cashbook_inbox' => env('ERP_BRS_CASHBOOK_INBOX_PATH', 'app/erp_brs/cashbook/inbox'),
        'processed' => env('ERP_BRS_PROCESSED_PATH', 'app/erp_brs/processed'),
        'rejected' => env('ERP_BRS_REJECTED_PATH', 'app/erp_brs/rejected'),
        'default_side' => env('ERP_BRS_DEFAULT_SIDE', 'debit'),
        'outbox' => env('ERP_BRS_OUTBOX_PATH', 'app/exports/outbox/brs'),
    ],
    'export_outbox' => env('EXPORT_OUTBOX_PATH', 'app/exports/outbox'),
    'cash_flow' => [
        'inbox' => env('CASH_FLOW_INBOX_PATH', 'app/cash_flow/inbox'),
        'processed' => env('CASH_FLOW_PROCESSED_PATH', 'app/cash_flow/processed'),
        'rejected' => env('CASH_FLOW_REJECTED_PATH', 'app/cash_flow/rejected'),
        'owner_email' => env('CASH_FLOW_OWNER_EMAIL'),
    ],
    'oracle_sync' => [
        'endpoint' => env('ORACLE_CASH_FLOW_ENDPOINT'),
        'token' => env('ORACLE_CASH_FLOW_TOKEN'),
        'lookback_days' => (int) env('ORACLE_SYNC_LOOKBACK_DAYS', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Processing Configuration
    |--------------------------------------------------------------------------
    | Settings for bulk file processing and performance optimization
    |
    */

    'processing' => [
        // Batch size for inserting transactions (higher = faster but more memory)
        'batch_size' => env('BANK_FILE_BATCH_SIZE', 1000),

        // Number of files per queue job. Keep this small so multiple workers can process bulk uploads in parallel.
        'file_job_batch_size' => env('BANK_FILE_JOB_BATCH_SIZE', 100),
        
        // Chunk size for reading Excel files
        'chunk_size' => env('BANK_FILE_CHUNK_SIZE', 500),
        
        // Maximum execution time for processing (in seconds)
        // Should match PHP max_execution_time
        'max_execution_time' => env('BANK_FILE_MAX_TIME', 300),
        
        // Queue job timeout (in seconds)
        'job_timeout' => env('BANK_JOB_TIMEOUT', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Export Configuration
    |--------------------------------------------------------------------------
    | Settings for bulk exports and memory optimization
    |
    */

    'export' => [
        // Number of records to process per chunk during export
        'chunk_size' => env('EXPORT_CHUNK_SIZE', 5000),
        
        // Maximum records per Excel sheet (0 = unlimited)
        'max_per_sheet' => env('EXPORT_MAX_PER_SHEET', 1000000),
        
        // Use streaming for exports (recommended for large files)
        'use_streaming' => env('EXPORT_USE_STREAMING', true),
    ],
];
