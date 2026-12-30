<?php

use App\Modules\DevInvoiceWorkflow\Chart;

return [
    'enabled' => env('DEV_INVOICE_MODULE_ENABLED', false) === true,
    'allowed' => env('DEV_MODULE_ALLOWED_EMAILS', ''),
    'otp' => env('INVOICE_OTP_ENABLED', false) !== false,
    'sandbox' => env('DEV_APPROVAL_SANDBOX_SIMULATION', false) === true,
    'mode' => env('EBS_INTEGRATION_MODE', 'MOCK'),
    'future' => false,
    'team' => env('DEV_INVOICE_SBU_USERS_ENABLED', false) === true,
    'approvers' => [],
    'allowedOrgs' => [],
    'responsibilities' => [],
    'mappedFeatures' => [],
    'referenceVerified' => false,
    'formRulesVerified' => false,
    'statutoryRequired' => [],
    'maxKB' => 5120,
    'storage' => storage_path('app/private/dev_invoice_workflow'),
    'endpoint' => env('DEV_INVOICE_GATEWAY_URL'),
    'token' => env('DEV_INVOICE_GATEWAY_TOKEN'),
    // Extract supplied for ledger 1001. Never use this as a live posting authorization.
    'periods' => [1001 => [
        ['name' => 'DEC-25', 'start' => '2025-12-01', 'end' => '2025-12-31', 'AP' => 'O', 'GL' => 'O', 'adjustment' => 'N'],
    ]],
    'segments' => array_keys(Chart::LABELS),
];
