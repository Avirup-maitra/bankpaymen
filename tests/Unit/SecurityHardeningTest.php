<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureMenuAccess;
use App\Http\Middleware\PrivateResponseHeaders;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\BulkUserImportService;
use App\Support\AccessRights;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    public function test_private_response_headers_sets_csp_permissions_policy_and_no_store_on_login(): void
    {
        $middleware = new PrivateResponseHeaders();
        $req = Request::create('http://epayment.bridgeroof.in/login', 'GET');
        $req->setRouteResolver(fn () => (new Route('GET', '/login', fn () => 'ok'))->name('login'));

        $resp = $middleware->handle($req, fn () => new Response('ok', 200));

        $this->assertSame('nosniff', $resp->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $resp->headers->get('X-Frame-Options'));
        $this->assertSame('same-origin', $resp->headers->get('Referrer-Policy'));
        $this->assertStringContainsString("default-src 'self'", (string) $resp->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("object-src 'none'", (string) $resp->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('camera=()', (string) $resp->headers->get('Permissions-Policy'));
        $this->assertNull($resp->headers->get('Strict-Transport-Security'));
        $this->assertStringContainsString('no-store', (string) $resp->headers->get('Cache-Control'));
    }

    public function test_private_response_headers_sets_hsts_only_on_https(): void
    {
        $middleware = new PrivateResponseHeaders();
        $req = Request::create('https://epayment.bridgeroof.in/login', 'GET');
        $req->setRouteResolver(fn () => (new Route('GET', '/login', fn () => 'ok'))->name('login'));

        $resp = $middleware->handle($req, fn () => new Response('ok', 200));

        $this->assertStringContainsString('max-age=31536000', (string) $resp->headers->get('Strict-Transport-Security'));
    }

    public function test_ensure_menu_access_blocks_unmapped_closures_and_allows_home(): void
    {
        $middleware = new EnsureMenuAccess();
        $user = new User();
        $user->role = 'VIEWER';
        $user->is_active = true;

        $unmappedReq = Request::create('/rogue', 'GET');
        $unmappedReq->setUserResolver(fn () => $user);
        $unmappedReq->setRouteResolver(fn () => new Route('GET', '/rogue', fn () => 'secret'));

        try {
            $middleware->handle($unmappedReq, fn () => new Response('secret', 200));
            $this->fail('Expected 403 for unmapped closure route.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $homeReq = Request::create('/', 'GET');
        $homeReq->setUserResolver(fn () => $user);
        $homeReq->setRouteResolver(fn () => (new Route('GET', '/', fn () => 'home'))->name('home'));

        $resp = $middleware->handle($homeReq, fn () => new Response('home', 200));
        $this->assertSame(200, $resp->getStatusCode());
    }

    public function test_login_request_has_distinct_account_strike_and_ip_throttle_keys(): void
    {
        $req = LoginRequest::create('/login', 'POST', ['email' => '  EMP001  '], [], [], ['REMOTE_ADDR' => '10.0.0.5']);
        $this->assertSame('emp001|10.0.0.5', $req->throttleKey());
        $this->assertSame('login-strikes:emp001|10.0.0.5', $req->strikeKey());
        $this->assertSame('login-ip:10.0.0.5', $req->ipThrottleKey());

        RateLimiter::clear($req->throttleKey());
        RateLimiter::clear($req->strikeKey());
        RateLimiter::clear($req->ipThrottleKey());

        $req->recordFailedAttempt();
        $this->assertSame(1, RateLimiter::attempts($req->throttleKey()));
        $this->assertSame(1, RateLimiter::attempts($req->ipThrottleKey()));

        RateLimiter::clear($req->throttleKey());
        RateLimiter::clear($req->strikeKey());
        RateLimiter::clear($req->ipThrottleKey());
    }

    public function test_password_defaults_reject_weak_passwords_and_accept_strong(): void
    {
        $weak = Validator::make(['password' => 'password12'], ['password' => [Password::defaults()]]);
        $this->assertTrue($weak->fails());

        $strong = Validator::make(['password' => 'StrongPass9!'], ['password' => [Password::defaults()]]);
        $this->assertFalse($strong->fails());
    }

    public function test_bulk_import_generated_passwords_are_unique_and_satisfy_policy(): void
    {
        $p1 = BulkUserImportService::generateSecurePassword(14);
        $p2 = BulkUserImportService::generateSecurePassword(14);

        $this->assertNotSame($p1, $p2);
        $this->assertSame(14, strlen($p1));
        $this->assertMatchesRegularExpression('/[A-Z]/', $p1);
        $this->assertMatchesRegularExpression('/[a-z]/', $p1);
        $this->assertMatchesRegularExpression('/\d/', $p1);
        $this->assertMatchesRegularExpression('/[^A-Za-z0-9]/', $p1);
        $this->assertFalse(Validator::make(['password' => $p1], ['password' => [Password::defaults()]])->fails());
    }

    public function test_new_admin_security_routes_are_mapped_in_access_rights(): void
    {
        $this->assertSame('users.create', AccessRights::ROUTES['admin.users.bulk-credentials'] ?? null);
        $this->assertSame('users.permissions', AccessRights::ROUTES['admin.users.mfa-reset'] ?? null);
    }

    public function test_auth_password_timeout_defaults_to_15_minutes(): void
    {
        $this->assertSame(900, (int) config('auth.password_timeout'));
    }

    public function test_ensure_active_account_rejects_mismatched_session_version(): void
    {
        $user = new class extends User {
            public function fresh($with = []): ?self
            {
                $copy = clone $this;
                $copy->is_active = true;
                $copy->session_version = 3;

                return $copy;
            }
        };
        $user->id = 99;
        $user->is_active = true;
        $user->session_version = 2;

        $session = $this->app['session.store'];
        $session->start();
        $session->put('auth.session_version', 2);

        $req = Request::create('/transactions', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $req->setLaravelSession($session);
        $req->setUserResolver(fn () => $user);

        $middleware = new EnsureActiveAccount();
        $resp = $middleware->handle($req, fn () => new Response('ok', 200));

        $this->assertSame(401, $resp->getStatusCode());
    }
}
