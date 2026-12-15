<?php

namespace Tests\Unit;

use App\Services\BulkUserImportService;
use App\Services\LoginCaptcha;
use App\Support\AccessRights;
use Tests\TestCase;

class LoginCaptchaAndBulkImportTest extends TestCase
{
    public function test_captcha_verifies_case_insensitively_and_is_single_use(): void
    {
        $code = LoginCaptcha::generate();

        $this->assertSame(6, strlen($code));
        $this->assertStringContainsString('<svg', LoginCaptcha::svg($code));
        $this->assertTrue(LoginCaptcha::verifyAndConsume(' ' . strtolower($code) . ' '));
        $this->assertFalse(LoginCaptcha::verifyAndConsume($code));
    }

    public function test_captcha_rejects_wrong_code_and_consumes_session_value(): void
    {
        $code = LoginCaptcha::generate();

        $this->assertFalse(LoginCaptcha::verifyAndConsume('ZZZZZZ'));
        $this->assertFalse(LoginCaptcha::verifyAndConsume($code));
    }

    public function test_bulk_user_import_maps_common_header_aliases(): void
    {
        $map = BulkUserImportService::mapHeaders(['Emp ID', 'Employee Name', 'Email Address', 'Initial Password']);

        $this->assertSame(0, $map['employee_no']);
        $this->assertSame(1, $map['name']);
        $this->assertSame(2, $map['email']);
        $this->assertSame(3, $map['password']);
    }

    public function test_bulk_user_routes_require_users_create_permission(): void
    {
        $this->assertSame('users.create', AccessRights::ROUTES['admin.users.bulk-template'] ?? null);
        $this->assertSame('users.create', AccessRights::ROUTES['admin.users.bulk-import'] ?? null);
    }
}
