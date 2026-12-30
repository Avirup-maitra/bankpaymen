<?php

namespace App\Modules\DevInvoiceWorkflow;

class OtpVerificationProvider implements ApprovalVerificationProvider
{
    public function verify(string $binding, ?string $challenge, ?string $code): array
    {
        abort(503, 'OTP delivery and verification are not configured.');
    }
}
