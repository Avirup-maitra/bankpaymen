<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsureMfaVerified;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class TotpMfaTest extends TestCase
{
    public function test_totp_matches_rfc6238_test_vector(): void
    {
        // RFC 6238 SHA1 secret: "12345678901234567890"
        $secret = TotpService::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', TotpService::codeForTimestamp($secret, 59));
        $this->assertSame('081804', TotpService::codeForTimestamp($secret, 1111111109));
    }

    public function test_totp_verify_accepts_adjacent_window_and_rejects_replay_for_user(): void
    {
        $secret = TotpService::generateSecret();
        $now = 1800000000;
        $code = TotpService::codeForTimestamp($secret, $now - 30);

        $this->assertNotNull(TotpService::verifyCode($secret, $code, $now));
        $this->assertNull(TotpService::verifyCode($secret, '000000', $now - 999));

        $user = new User();
        $user->id = 999001;

        $this->assertTrue(TotpService::verifyForUser($user, $secret, $code, $now));
        // Exact same step cannot be replayed
        $this->assertFalse(TotpService::verifyForUser($user, $secret, $code, $now));
    }

    public function test_provisioning_uri_uses_expected_parameters(): void
    {
        $user = new User();
        $user->employee_no = 'EMP100';
        $secret = TotpService::generateSecret();

        $uri = TotpService::provisioningUri($user, $secret);
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('secret='.$secret, $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }

    public function test_mfa_middleware_blocks_unverified_mfa_user_and_allows_challenge(): void
    {
        $middleware = new EnsureMfaVerified();
        $user = new User();
        $user->mfa_enabled = true;
        $user->role = 'ADMIN';

        $session = $this->app['session.store'];
        $session->start();
        $session->put('auth.mfa_verified', false);

        $blockedReq = Request::create('/transactions', 'GET');
        $blockedReq->setLaravelSession($session);
        $blockedReq->setUserResolver(fn () => $user);
        $blockedReq->setRouteResolver(fn () => (new Route('GET', '/transactions', fn () => 'ok'))->name('transactions.index'));

        $blockedResp = $middleware->handle($blockedReq, fn () => new Response('ok', 200));
        $this->assertSame(302, $blockedResp->getStatusCode());
        $this->assertStringContainsString('/mfa/challenge', (string) $blockedResp->headers->get('Location'));

        $challengeReq = Request::create('/mfa/challenge', 'GET');
        $challengeReq->setLaravelSession($session);
        $challengeReq->setUserResolver(fn () => $user);
        $challengeReq->setRouteResolver(fn () => (new Route('GET', '/mfa/challenge', fn () => 'ok'))->name('mfa.challenge'));

        $challengeResp = $middleware->handle($challengeReq, fn () => new Response('ok', 200));
        $this->assertSame(200, $challengeResp->getStatusCode());
    }

    public function test_mfa_fields_are_hidden_from_serialization(): void
    {
        $user = new User();
        $user->mfa_secret = 'ABCDEFGH23456789';
        $user->mfa_recovery_codes = ['hash1', 'hash2'];
        $user->password = 'secret';

        $arr = $user->toArray();
        $this->assertArrayNotHasKey('mfa_secret', $arr);
        $this->assertArrayNotHasKey('mfa_recovery_codes', $arr);
        $this->assertArrayNotHasKey('password', $arr);
    }

    public function test_mfa_recovery_codes_generate_eight_unique_formatted_codes(): void
    {
        $result = TotpService::generateRecoveryCodes();
        $this->assertCount(8, $result['plain']);
        $this->assertCount(8, $result['hashed']);
        $this->assertCount(8, array_unique($result['plain']));
        foreach ($result['plain'] as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        }
    }
}
