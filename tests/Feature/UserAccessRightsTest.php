<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BankFile;
use App\Models\BankTransaction;
use App\Models\User;
use App\Support\AccessRights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserAccessRightsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'VIEWER', array $rights = []): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        $user->forceFill(['permission_overrides' => $rights])->save();

        return $user;
    }

    public function test_menu_denial_hides_navigation_and_blocks_direct_routes(): void
    {
        $u = $this->user('VIEWER', ['transactions.view' => false]);
        $this->actingAs($u)->get('/dashboard')->assertOk()->assertDontSee('title="Transactions"', false);
        foreach (['/transactions', '/transactions/export', '/export/transaction/1', '/transactions/1/history'] as $path) {
            $this->get($path)->assertForbidden();
        }
    }

    public function test_action_can_be_denied_without_hiding_read_only_menu(): void
    {
        $u = $this->user('UPLOADER', ['reconciliation.run' => false, 'reconciliation.import' => false, 'reconciliation.mapping' => false]);
        $this->actingAs($u)->get('/reconciliation')->assertOk()->assertDontSee('<button class="button primary">Run reconciliation</button>', false);
        $this->post('/reconciliation/run')->assertForbidden();
        $this->post('/reconciliation/import/mapping')->assertForbidden();
        $this->post('/reconciliation/import/cashbook')->assertForbidden();
        $this->get('/reconciliation/sample/mapping?format=csv')->assertOk();
    }

    public function test_explicit_grants_enable_upload_actions_independently(): void
    {
        $u = $this->user('VIEWER', ['uploads.view' => true, 'uploads.create' => false, 'preview.view' => true, 'preview.inspect' => true]);
        $this->actingAs($u)->get('/bulk-upload/files')->assertOk();
        $this->post('/bulk-upload/files')->assertForbidden();
        $this->get('/upload-preview')->assertOk();
        $this->post('/upload-preview')->assertSessionHasErrors('file');
    }

    public function test_global_export_permission_also_requires_cross_user_data_scope(): void
    {
        $u = $this->user('ADMIN', ['data.all' => false]);
        $this->actingAs($u)->get('/exports')->assertForbidden();
        $this->post('/export/all')->assertForbidden();
        $this->assertFalse($u->canViewAllData());
    }

    public function test_rights_update_is_audited_and_unknown_or_self_updates_rejected(): void
    {
        $admin = $this->user('ADMIN');
        $target = $this->user();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])->put('/admin/users/'.$target->id.'/permissions', ['rights' => ['transactions.export' => 'deny'], 'reason' => 'Read-only reporting'])->assertRedirect();
        $this->assertFalse($target->fresh()->hasAccess('transactions.export'));
        $this->assertTrue(AuditLog::where('action', 'user_rights_updated')->where('entity_id', $target->id)->exists());
        $this->put('/admin/users/'.$admin->id.'/permissions', ['rights' => ['users.permissions' => 'deny'], 'reason' => 'self'])->assertStatus(422);
        $this->put('/admin/users/'.$target->id.'/permissions', ['rights' => ['invented.right' => 'allow'], 'reason' => 'invalid'])->assertSessionHasErrors('rights');
        $this->get('/admin/users')->assertOk()->assertSee('Access rights');
    }

    public function test_delegated_admin_cannot_escalate_accounts_or_modify_administrators(): void
    {
        $u = $this->user('VIEWER', ['users.view' => true, 'users.create' => true, 'users.update' => true, 'users.delete' => true, 'users.permissions' => true]);
        $admin = $this->user('ADMIN');
        $this->assertFalse($u->hasAccess('users.permissions'));
        $this->actingAs($u)->put('/admin/users/'.$admin->id, ['role' => 'VIEWER', 'is_active' => 1])->assertForbidden();
        $this->post('/admin/users', ['name' => 'Escalated', 'email' => 'new@example.test', 'password' => 'Strong#Test8593', 'role' => 'ADMIN'])->assertForbidden();
        $this->put('/admin/users/'.$admin->id.'/permissions', ['rights' => ['data.all' => 'allow'], 'reason' => 'escalate'])->assertForbidden();
    }

    public function test_delete_right_does_not_grant_access_to_another_owners_record(): void
    {
        $owner = $this->user();
        $actor = $this->user('VIEWER', ['transactions.delete' => true]);
        $file = BankFile::create(['original_filename' => 'test', 'stored_path' => 'test', 'bank_type' => 'SBI', 'source_type' => 'MANUAL', 'created_by' => $owner->id, 'received_at' => now(), 'file_hash' => str_repeat('a', 64)]);
        $row = BankTransaction::create(['bank_file_id' => $file->id, 'row_number' => 1, 'amount' => 100, 'import_status' => 'OK']);
        $this->actingAs($actor)->delete('/transactions/'.$row->id)->assertForbidden();
        $this->assertNull($row->fresh()->deleted_at);
    }

    public function test_login_destination_and_inactive_accounts(): void
    {
        $u = $this->user('VIEWER', array_fill_keys(AccessRights::keys(), false));
        $this->assertSame('profile.edit', AccessRights::landing($u));
        $this->actingAs($u)->get('/profile')->assertOk();
        $u->update(['is_active' => false]);
        $this->get('/profile')->assertForbidden();
    }

    public function test_all_business_routes_have_an_explicit_policy(): void
    {
        $allowed = ['profile.sessions.revoke', 'captcha.image', 'reconciliation.import', 'admin.config.update', 'profile.edit', 'profile.update', 'profile.destroy'];
        foreach (app('router')->getRoutes() as $route) {
            if (str_contains($route->getActionName(), 'Controllers\\Auth\\')) {
                continue;
            }
            if (str_contains($route->getActionName(), 'App\\Http\\Controllers\\')) {
                $this->assertTrue(isset(AccessRights::ROUTES[$route->getName()]) || in_array($route->getName(), $allowed), $route->uri().' has no permission policy');
            }
        }
    }

    public function test_permission_revocation_applies_to_an_already_authenticated_user(): void
    {
        $user=$this->user();
        $this->actingAs($user)->get('/transactions')->assertOk();
        User::whereKey($user->id)->update(['permission_overrides'=>json_encode(['transactions.view'=>false])]);
        $this->get('/transactions')->assertForbidden();
        $this->get('/profile')->assertOk();
    }
}
