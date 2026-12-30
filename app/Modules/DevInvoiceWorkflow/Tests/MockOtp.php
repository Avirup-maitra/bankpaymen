<?php

namespace App\Modules\DevInvoiceWorkflow\Tests;

use App\Modules\DevInvoiceWorkflow\OtpVerificationProvider;

final class MockOtp extends OtpVerificationProvider
{
    public int $tries = 0;

    private string $hash;

    public function __construct(public string $binding, public int $expires)
    {
        $this->hash = password_hash('038271', PASSWORD_DEFAULT);
    }

    public function verify(string $binding, ?string $challenge, ?string $code): array
    {
        abort_unless($challenge === 'test-id' && $this->expires > time() && $this->tries < 3 && hash_equals($this->binding, $binding), 403);
        $this->tries++;
        abort_unless(password_verify($code ?? '', $this->hash), 403);
        $this->expires = 0;

        return ['otp_mode' => 'EMAIL_OTP', 'otp_verification_status' => 'VERIFIED', 'otp_challenge_id' => $challenge, 'otp_verified_at' => now('UTC')->toIso8601String()];
    }
}
