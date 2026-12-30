<?php

namespace App\Modules\DevInvoiceWorkflow;

interface ApprovalVerificationProvider
{
    public function verify(string $binding, ?string $challenge, ?string $code): array;
}
