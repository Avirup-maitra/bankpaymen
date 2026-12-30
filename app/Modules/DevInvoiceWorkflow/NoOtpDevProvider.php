<?php

namespace App\Modules\DevInvoiceWorkflow;

final class NoOtpDevProvider implements ApprovalVerificationProvider
{
    public function verify(string $binding, ?string $challenge, ?string $code): array
    {
        return ['otp_mode' => 'NONE_PHASE1', 'otp_verification_status' => 'SKIPPED_PHASE1', 'otp_challenge_id' => null, 'otp_verified_at' => null];
    }
}
