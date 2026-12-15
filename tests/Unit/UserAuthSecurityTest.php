<?php

namespace Tests\Unit;

use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\User;
use App\Support\AccessRights;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class UserAuthSecurityTest extends TestCase
{
    public function test_ensure_password_changed_redirects_web_and_blocks_json(): void
    {
        $middleware = new EnsurePasswordChanged();
        $user = new User();
        $user->must_change_password = true;

        $webReq = Request::create('/transactions', 'GET');
        $webReq->setUserResolver(fn () => $user);
        $webReq->setRouteResolver(fn () => (new Route('GET', '/transactions', fn () => 'ok'))->name('transactions.index'));

        $webResp = $middleware->handle($webReq, fn () => new Response('ok', 200));
        $this->assertSame(302, $webResp->getStatusCode());
        $this->assertStringContainsString('/profile', (string) $webResp->headers->get('Location'));

        $jsonReq = Request::create('/transactions', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $jsonReq->setUserResolver(fn () => $user);
        $jsonReq->setRouteResolver(fn () => (new Route('GET', '/transactions', fn () => 'ok'))->name('transactions.index'));

        $jsonResp = $middleware->handle($jsonReq, fn () => new Response('ok', 200));
        $this->assertSame(403, $jsonResp->getStatusCode());
    }

    public function test_ensure_password_changed_allows_profile_and_password_update(): void
    {
        $middleware = new EnsurePasswordChanged();
        $user = new User();
        $user->must_change_password = true;

        foreach (['profile.edit', 'password.update', 'logout'] as $allowedRoute) {
            $req = Request::create('/allowed', 'GET');
            $req->setUserResolver(fn () => $user);
            $req->setRouteResolver(fn () => (new Route('GET', '/allowed', fn () => 'ok'))->name($allowedRoute));

            $resp = $middleware->handle($req, fn () => new Response('ok', 200));
            $this->assertSame(200, $resp->getStatusCode(), "Expected {$allowedRoute} to be allowed");
        }
    }

    public function test_export_users_route_requires_users_view_permission(): void
    {
        $this->assertSame('users.view', AccessRights::ROUTES['admin.users.export'] ?? null);
    }
}
